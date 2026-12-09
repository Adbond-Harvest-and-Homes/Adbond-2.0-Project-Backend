<?php

namespace app\Http\Controllers\Client;

use Illuminate\Http\Request;
use app\Http\Controllers\Controller;

use app\Http\Resources\InstallmentDiscountResource;

use app\Services\DiscountService;
use app\Services\PackageService;

use app\Enums\DiscountType;

use app\Utilities;

class DiscountController extends Controller
{
    
    protected $discountService;

    public function __construct(DiscountService $discountService)
    {
        $this->discountService = $discountService;
    }

    public function installments(Request $request)
    {
        // With ?packageId=, the plans the client can choose for that package (its category's
        // plans, including outright where set). Without it, the general installment plans.
        if ($request->query('packageId')) {
            $package = (new PackageService)->package($request->query('packageId'), ['project']);
            if (!$package) return Utilities::error402("Package was not found");
            $installments = $this->discountService->plansForPackage($package);
        } else {
            $installments = $this->discountService->getGeneralInstallmentDurations();
        }

        return Utilities::ok(InstallmentDiscountResource::collection($installments));
    }
}
