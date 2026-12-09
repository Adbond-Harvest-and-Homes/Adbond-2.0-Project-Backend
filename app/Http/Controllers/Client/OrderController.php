<?php

namespace app\Http\Controllers\Client;

use Illuminate\Http\Request;
use app\Http\Controllers\Controller;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Auth;

use app\Http\Requests\Client\PrepareOrder;

use app\Services\OrderService;
use app\Services\PromoCodeService;
use app\Services\PromoService;
use app\Services\PackageService;
use app\Services\FamilyMemberService;
use app\Services\DiscountService;

use app\Http\Resources\FamilyMemberResource;

use app\Enums\PackageType;
use app\Enums\InvestmentRedemptionOption;

use app\Utilities;

class OrderController extends Controller
{
    private $orderService;
    private $promoCodeService;
    private $promoService;
    private $packageService;
    private $familyMemberService;
    private $discountService;

    public function __construct()
    {
        $this->discountService = new DiscountService;
        $this->orderService = new OrderService;
        $this->packageService = new PackageService;
        $this->promoCodeService = new PromoCodeService;
        $this->promoService = new PromoService;
        $this->familyMemberService = new FamilyMemberService;
    }

    public function prepareOrder(PrepareOrder $request)
    {
        try {
            $data = $request->validated();

            $package = $this->packageService->package($data['packageId']);
            if (!$package) return Utilities::error402("Package was not found");

            $familyMember = null;
            if (isset($data['familyMemberId'])) {
                $familyMember = $this->familyMemberService->find($data['familyMemberId'], Auth::guard('client')->user()->id);
                if (!$familyMember) return Utilities::error402("Family member not found");
            }

            if ($package->type == PackageType::INVESTMENT->value) {
                if (!isset($data['redemptionOption'])) return Utilities::error402("You must select a redemption option");
                if ($data['redemptionOption'] == InvestmentRedemptionOption::PROFIT_ONLY->value || $data['redemptionOption'] == InvestmentRedemptionOption::PROPERTY->value) {
                    // if(!isset($data['redemptionPackageId'])) return Utilities::error402("You must select the redemption package");
                    $data['redemptionPackageId'] = $package->redemption_package_id;
                }
            }

            if ($package->available_units < $data['units']) return Utilities::error402("Available Units is not up to " . $data['units']);

            // Categories with their own payment plans (Land, Agro, Homes): only those installment plans can be chosen
            $projectTypeId = $package->project?->project_type_id;
            if ($data['isInstallment'] && $package->type != PackageType::BOND->value && $this->discountService->categoryHasPlans($projectTypeId)) {
                $duration = (int)($data['installmentCount'] ?? 0);
                $plan = ($duration > 0) ? $this->discountService->getInstallmentDuration($duration, $projectTypeId) : null;
                if (!$plan) {
                    $available = $this->discountService->plansForPackage($package)
                        ->where('duration', '>', 0)
                        ->map(fn ($p) => $p->duration . " Months")
                        ->implode(", ");
                    return Utilities::error402("This installment plan is not available for this package. Available plans: " . $available);
                }
            }

            $promoCodeDiscount = null;
            if (isset($data['promoCode'])) {
                $res = $this->promoCodeService->validatePromoCode($data['promoCode'], $package);
                if (!$res['valid']) return Utilities::error402("This Promo code is not valid");
                $promoCodeDiscount = [
                    "discount" => $res['discount'] ?? null,
                    "discountAmount" => $res['discountAmount'] ?? null,
                    "combineWithFullPaymentDiscount" => $res['combineWithFullPaymentDiscount'] ?? true
                ];
            }

            // $promoCodeDiscount = (isset($data['promoCode'])) ? $this->promoCodeService->validatePromoCode($data['promoCode'], $package)['discount'] : null;
            $promos = $this->promoService->getPromos($package, Auth::guard('client')->user());
            $processingData = ["amount" => ($package->amount * $data['units']), "isInstallment" => $data['isInstallment'], "packageType" => $package->type, "projectTypeId" => $projectTypeId];
            if ($data['isInstallment']) $processingData['duration'] = $data['installmentCount'];
            $amountDetail = $this->orderService->getPayable($processingData, $promos, $promoCodeDiscount);

            $processingId  = (isset($data['processingId'])) ? $data['processingId'] : Utilities::getOrderProcessingId();

            $data['amountDetail'] = $amountDetail;

            // if($data['isInstallment']) {
            //     // if its installment payment, ensure that the client is not paying less than the minimum
            //     $minPayable = round($amountDetail['amount']/$data['installmentCount'], 2);
            //     if($data['amount'] < $minPayable) return Utilities::error402("You cannot pay less than ".$minPayable);
            //     if($data['amount'] > $amountDetail['amount']) return Utilities::error402("you cannot pay more than ".$amountDetail['amount']);
            // }

            $data['amountPayable'] = ($data['isInstallment']) ? $data['amount'] : $amountDetail['amount'];
            // Stash the client id so a server-initiated flow (e.g. the Opay webhook,
            // which has no authenticated request) can re-authenticate as this client
            // before running the payment pipeline.
            $data['clientId'] = Auth::guard('client')->user()->id;
            // Cache this data to be used to complete the order processing
            if (isset($data['processingId'])) Cache::forget('order_processing_' . $processingId);
            Cache::put('order_processing_' . $processingId, $data, now()->addHours(12));

            $processedData = Cache::get('order_processing_' . $processingId);
            Utilities::logStuff($processedData);

            return Utilities::ok([
                "processingId" => $processingId,
                "package" => $package->name,
                "units" => $data['units'],
                "amountPerUnit" => $package->amount,
                "totalAmount" => $package->amount * $data['units'],
                "amountPayable" => $data['amountPayable'],
                "appliedDiscounts" => $amountDetail,
                "buyingFor" => $familyMember ? new FamilyMemberResource($familyMember) : "self"
            ]);
        } catch (\Exception $e) {
            return Utilities::error($e, 'An error occurred while trying to perform this operation, Please try again later or contact support');
        }
    }
}
