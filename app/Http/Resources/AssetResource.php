<?php

namespace app\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

use app\Http\Resources\PackageResource;
use app\Http\Resources\FileResource;
use app\Http\Resources\ClientBriefResource;
use app\Http\Resources\ClientBondResource;
use app\Http\Resources\FamilyMemberResource;
use app\Http\Resources\OrderDiscountResource;

use Illuminate\Database\Eloquent\Relations\MorphTo;

use app\Models\Order;
use app\Models\ClientInvestment;
use app\Models\ClientBond;
use app\Models\Offer;

use app\Enums\ClientPackageOrigin;

use app\Utilities;

class AssetResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            "id" => $this->id,
            "type" => $this->origin,
            "client" => new ClientBriefResource($this->whenLoaded("client")),
            "owner" => $this->owner_type ? new FamilyMemberResource($this->owner) : null,
            "package" => $this->package->name,
            "media" => FileResource::collection($this->package->media),
            "project_identifier" => $this->identifier,
            "project" => $this->package?->project?->name,
            "projectType" => $this->package?->project?->projectType?->name,
            "purchaseAt" => $this->created_at->format('F j, Y'),
            "purchaseId" => $this->purchase_id,
            "amount" => $this->amount, //($this->origin == ClientPackageOrigin::ORDER->value) ? $this->purchase?->amount_payable : $this->purchase?->price,
            "location" => $this->package?->state,
            "address" => $this->package?->address,
            "description" => $this->package?->description,
            "units" => $this->units,
            "size" => $this->package?->size,
            "amountPaid" => $this->amountPaid(),
            "makePayment" => $this->makePaymentFlag(),
            "paymentPlan" => $this->paymentPlan(),
            "amountPerInstallment" => $this->installmentAmount(),
            "installmentCount" => $this->installmentCount(),
            "discounts" => OrderDiscountResource::collection($this->underlyingOrder()?->discounts ?? collect()),
            "interest" => $this->interest(),
            "requestedSwitch" => $this->requestedSwitch(),
            "valuation" => ($this->package) ? $this->package->amount * $this->units : null,
            "nextPaymentDate" => $this->payment_due_date,
            "appreciation" => $this->appreciation(),
            "balance" => $this->balance(),
            "status" => $this->status(),
            "active" => ($this->origin == ClientPackageOrigin::ORDER->value && !$this->purchase?->completed) ? true : false,
            "sold" => $this->sold > 0,
            "onOffer" => $this->onOffer(),
            "doaUploaded" => ($this->doa()) ? true : false,
            "files" => FileResource::collection($this->documentFiles()),
            "bond" => $this->when($this->origin == ClientPackageOrigin::BOND->value, function () {
                return ($this?->purchase) ? new ClientBondResource($this->purchase) : null;
            }),
            // "returns" => $this->investmentReturns()
        ];
    }

    // private function package()
    // {
    //     if($this->origin == ClientPackageOrigin::INVESTMENT->value) {
    //         $package = $this->purchase->order
    //     }
    // }

    /**
     * Relations to eager load on a list of assets so discounts don't cost a query per row.
     */
    public static function eagerLoads(): array
    {
        return [
            'purchase' => function (MorphTo $morphTo) {
                $morphTo->morphWith([
                    Order::class => ['discounts'],
                    ClientInvestment::class => ['order.discounts'],
                    ClientBond::class => ['order.discounts'],
                    Offer::class => ['acceptedBid'],
                ]);
            },
        ];
    }

    /**
     * The order behind the asset: the purchase itself for an order, else the purchase's order.
     * Offers have none.
     */
    private function underlyingOrder()
    {
        if ($this->origin == ClientPackageOrigin::ORDER->value) return $this->purchase;
        if ($this->origin == ClientPackageOrigin::INVESTMENT->value || $this->origin == ClientPackageOrigin::BOND->value) {
            return $this->purchase?->order;
        }
        return null;
    }

    /**
     * Interest from the payment plan, same shape as OrderResource: null when there is none,
     * which includes every order placed before payment-plan interest existed.
     */
    private function interest()
    {
        $order = $this->underlyingOrder();
        return ($order?->interest_percentage)
            ? ["percentage" => $order->interest_percentage, "amount" => $order->interest_amount]
            : null;
    }

    private function documentFiles()
    {
        $files = $this->files;
        if ($this->origin == ClientPackageOrigin::BOND->value && $this->purchase?->mou) {
            $files = $files->push($this->purchase->mou);
        }
        return $files;
    }

    private function appreciation()
    {
        $currentWorth = $this->package->amount * $this->purchase?->units ?? 0;
        // dd($currentWorth);
        $purchaseWorth = 0;
        if ($this->origin == ClientPackageOrigin::ORDER->value) {
            $purchaseWorth = ($this->purchase?->unit_price ?? 0) * ($this->purchase?->units ?? 0);
        } else {
            $purchaseWorth = $this->purchase?->price ?? 0;
        }
        // dd($purchaseWorth);
        return Utilities::calculateAppreciation($currentWorth, $purchaseWorth);
    }

    private function amountPaid()
    {
        // if($this->purchase_complete==0) {
        if ($this->origin == ClientPackageOrigin::INVESTMENT->value || $this->origin == ClientPackageOrigin::BOND->value) return $this->purchase->order->amount_payed;
        // An asset bought from another client: the offers table has no amount_payed, so it's the accepted bid
        // price once the offer is fully paid, and nothing before.
        if ($this->origin == ClientPackageOrigin::OFFER->value) {
            if (!$this->purchase?->completed) return 0;
            return $this->purchase->acceptedBid?->price ?? $this->purchase->price;
        }
        return $this->purchase?->amount_payed;
        // }
        // return $this->amount;
    }

    private function balance()
    {
        if ($this->origin == ClientPackageOrigin::ORDER->value) {
            return $this->purchase?->balance;
        }
        if ($this->origin == ClientPackageOrigin::INVESTMENT->value || $this->origin == ClientPackageOrigin::BOND->value) {
            return $this->purchase?->order?->balance;
        }
        return 0;
    }

    private function installmentCount()
    {
        if ($this->origin == ClientPackageOrigin::ORDER->value || $this->origin == ClientPackageOrigin::INVESTMENT->value || $this->origin == ClientPackageOrigin::BOND->value) {
            $order = ($this->origin == ClientPackageOrigin::ORDER->value) ? $this?->purchase : $this->purchase->order;
            return ($order?->is_installment == 1) ? $order->installment_count : null;
        }
        return null;
    }

    private function installmentAmount()
    {
        if ($this->origin == ClientPackageOrigin::ORDER->value || $this->origin == ClientPackageOrigin::INVESTMENT->value || $this->origin == ClientPackageOrigin::BOND->value) {
            $order = ($this->origin == ClientPackageOrigin::ORDER->value) ? $this?->purchase : $this->purchase->order;
            return ($order?->is_installment == 1) ? $order->amount_per_installment : null;
        }
        return null;
    }

    private function paymentPlan()
    {

        if ($this->origin == ClientPackageOrigin::ORDER->value || $this->origin == ClientPackageOrigin::INVESTMENT->value || $this->origin == ClientPackageOrigin::BOND->value) {
            $order = ($this->origin == ClientPackageOrigin::ORDER->value) ? $this?->purchase : $this->purchase->order;
            return ($order?->is_installment == 1) ? "installment" : "one-off";
        }
        return "one-off";
    }

    private function investmentReturns()
    {
        if ($this->origin == ClientPackageOrigin::INVESTMENT->value) {
            $investment = $this->purchase;
            if ($investment) {
                return [
                    "returns" => ($investment->amount) ? $investment->amount : $investment->percentage . '%',
                    "timeline" => $investment->duration . 'Months',
                    "duration" => $investment->timeline . 'Months'
                ];
            }
        }
        return null;
    }

    private function makePaymentFlag()
    {
        $flag = false;
        if ($this->origin == ClientPackageOrigin::ORDER->value && $this->purchase->is_installment == 1) {
            // if($this->purchase->installment_count){
            //     $flag = ($this->purchase->installment_count > $this->purchase->installments_payed);
            // }else{
            //     $flag = ($this->balance() > 0);
            // }
            $flag = ($this->balance() > 0);
        }
        $payments = $this->purchase->payments;
        if (!$payments || $payments->count() == 0) {
            $flag = true;
        } else {
            foreach ($payments as $payment) {
                if ($payment->confirmed === null) $flag = false;
            }
        }
        // if($this->requestedSwitch() && ) $flag = false;
        return $flag;
    }

    private function status()
    {
        $status = "pending";
        $orderOfferOrigins = [ClientPackageOrigin::ORDER->value, ClientPackageOrigin::OFFER->value];
        if (in_array($this->origin, $orderOfferOrigins)) {
            if ($this->purchase->completed == 1) $status = "completed";
        } else {
            if ($this->purchase->order->completed == 1) $status = "completed";
        }
        return $status;
    }
}
