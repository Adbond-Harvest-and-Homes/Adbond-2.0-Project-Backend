<?php

namespace app\Services;

use Illuminate\Support\Facades\Mail;

use app\Models\Order;
use app\Models\Discount;
use app\Models\OrderDiscount;
use app\Models\InstallmentDiscount;
use app\Models\ProjectType;

use app\Enums\OrderDiscountType;
use app\Enums\FilePurpose;
use app\Enums\ClientPackageOrigin;
use app\Enums\FileTypes;
use app\Enums\PackageType;
use app\Enums\OrderType;

use app\Helpers;
use app\Utilities;

use app\Services\ClientPackageService;
use app\Services\ClientInvestmentService;
use app\Services\ClientBondService;
use app\Services\FileService;
use app\Services\CommissionService;
use app\Services\DiscountService;

use app\Enums\Measurement;

/**
 * Order service class
 */
class OrderService
{

    private function getAppliedDiscountFromDiscountObj($discountObj, $discountedAmount)
    {
        $fullPaymentDiscount = $discountObj->discount;
        $discountMeasurement = $discountObj->discount_measurement;
        $isPercentage = $discountMeasurement == Measurement::PERCENTAGE->value;
        $discountArr = Utilities::getDiscount($discountedAmount, $fullPaymentDiscount, $isPercentage);
        $discountedAmount = $discountArr['amount'];
        return [
            "name" => "Full Payment Discount",
            "type" => OrderDiscountType::FULL_PAYMENT->value,
            "discount" => $fullPaymentDiscount,
            "amount" => $discountArr['amount'],
            "discountedAmount" => $discountArr['discountedAmount']
        ];
    }

    public function order($id, $with = [])
    {
        return Order::with($with)->where("id", $id)->first();
    }

    public function getPayable($data, $promos, $promoCodeDiscount = null)
    {
        $appliedDiscounts = [];
        $discountedAmount = $data['amount'];
        // A promo code can be configured (via its combineWithFullPaymentDiscount flag) to replace
        // the default payment-type discount (full-payment discount for one-off, installment
        // duration discount for installment) instead of stacking on top of it.
        $applyDefaultPaymentDiscount = !($promoCodeDiscount && array_key_exists('combineWithFullPaymentDiscount', $promoCodeDiscount) && $promoCodeDiscount['combineWithFullPaymentDiscount'] === false);
        $interest = null;

        // Categories (Land, Agro, Homes) with their own payment plans: the chosen plan sets the
        // discount or interest, for investment and non-investment packages alike. Bonds keep their own discounts.
        $discountService = new DiscountService;
        $projectTypeId = $data['projectTypeId'] ?? null;
        $usesCategoryPlans = $discountService->usesCategoryPlans($data['packageType'], $projectTypeId);

        if ($usesCategoryPlans) {
            $duration = $data['isInstallment'] ? (int)$data['duration'] : InstallmentDiscount::OUTRIGHT;
            $plan = $discountService->getInstallmentDuration($duration, $projectTypeId);

            if ($plan && $plan->discount > 0 && $applyDefaultPaymentDiscount) {
                $discountArr = Utilities::getDiscount($discountedAmount, $plan->discount);
                $discountedAmount = $discountArr['amount'];
                $appliedDiscounts[] = [
                    "name" => $data['isInstallment'] ? $duration . " Months Installment Payment Discount" : "Full Payment Discount",
                    "type" => $data['isInstallment'] ? OrderDiscountType::INSTALLMENT_PAYMENT->value : OrderDiscountType::FULL_PAYMENT->value,
                    "discount" => $plan->discount,
                    "amount" => $discountArr['amount'],
                    "discountedAmount" => $discountArr['discountedAmount']
                ];
            } elseif (!$plan && !$data['isInstallment'] && $applyDefaultPaymentDiscount && $data['packageType'] == PackageType::NON_INVESTMENT->value) {
                // No outright plan for this category (e.g. Homes): use the general full-payment discount
                $fullPaymentDiscountObj = Discount::fullPayment();
                if ($fullPaymentDiscountObj) {
                    $appliedDiscount = $this->getAppliedDiscountFromDiscountObj($fullPaymentDiscountObj, $discountedAmount);
                    $appliedDiscounts[] = $appliedDiscount;
                    $discountedAmount = $appliedDiscount['amount'];
                }
            }

            if ($plan && $plan->interest > 0) {
                $interestAmount = round(($plan->interest / 100) * $discountedAmount, 2);
                $discountedAmount += $interestAmount;
                $interest = [
                    "name" => $duration . " Months Installment Interest",
                    "percentage" => $plan->interest,
                    "amount" => $interestAmount
                ];
            }
        }

        if (!$usesCategoryPlans && $data['packageType'] == PackageType::NON_INVESTMENT->value && !$data['isInstallment']) {
            $fullPaymentDiscountObj =  $applyDefaultPaymentDiscount ? Discount::fullPayment() : null;
            if ($fullPaymentDiscountObj) {
                $appliedDiscount = $this->getAppliedDiscountFromDiscountObj($fullPaymentDiscountObj, $discountedAmount);
                $appliedDiscounts[] = $appliedDiscount;
                $discountedAmount = $appliedDiscount['amount'];
            }
            // $fullPaymentDiscount = $fullPaymentDiscountObj->discount;
            // $discountMeasurement = $fullPaymentDiscountObj->discount_measurement;
            // $isPercentage = $discountMeasurement == Measurement::PERCENTAGE->value;
            // $discountArr = Utilities::getDiscount($discountedAmount, $fullPaymentDiscount, $isPercentage);
            // $discountedAmount = $discountArr['amount'];
            // $appliedDiscounts[] = [
            //     "name" => "Full Payment Discount",
            //     "type" => OrderDiscountType::FULL_PAYMENT->value,
            //     "discount" => $fullPaymentDiscount,
            //     "amount" => $discountArr['amount'],
            //     "discountedAmount" => $discountArr['discountedAmount']
            // ];
        }
        if (!$usesCategoryPlans && $data['packageType'] == PackageType::NON_INVESTMENT->value && $data['isInstallment'] && $applyDefaultPaymentDiscount) {
            $installment = $discountService->getInstallmentDuration($data['duration']);
            if ($installment) {
                $discountArr = Utilities::getDiscount($discountedAmount, $installment->discount);
                $discountedAmount = $discountArr['amount'];
                $appliedDiscounts[] = [
                    "name" => $data['duration'] . "Months Installment Payment Discount",
                    "type" => OrderDiscountType::INSTALLMENT_PAYMENT->value,
                    "discount" => $installment->discount,
                    "amount" => $discountArr['amount'],
                    "discountedAmount" => $discountArr['discountedAmount']
                ];
            }
        }

        //Bond Payment (bonds in a category whose plans cover bonds, e.g. Homes, are priced by those plans instead)
        if (!$usesCategoryPlans && $data['packageType'] == PackageType::BOND->value) {
            $bondDiscountObj = ($data['isInstallment']) ? Discount::bondInstallment() : Discount::bond();
            if ($bondDiscountObj) {
                $appliedDiscount = $this->getAppliedDiscountFromDiscountObj($bondDiscountObj, $discountedAmount);
                $appliedDiscounts[] = $appliedDiscount;
                $discountedAmount = $appliedDiscount['amount'];
            }
        }

        if ($promoCodeDiscount && ($promoCodeDiscount['discount'] || $promoCodeDiscount['discountAmount'])) {
            $isPercentage = $promoCodeDiscount['discount'] ? true : false;
            $discount = $promoCodeDiscount['discount'] ?: $promoCodeDiscount['discountAmount'];
            $discountArr = Utilities::getDiscount($discountedAmount, $discount, $isPercentage);
            $discountedAmount = $discountArr['amount'];
            $appliedDiscounts[] = [
                "name" => "Promo Code Discount",
                "type" => OrderDiscountType::PROMO->value,
                "discount" => $discount,
                "amount" => $discountArr['amount'],
                "discountedAmount" => $discountArr['discountedAmount']
            ];
        }
        if (count($promos) > 0) {
            foreach ($promos as $promo) {
                $isPercentage = ($promo->discount) ? true : false;
                $discount = ($promo->discount) ? $promo->discount : $promo->discount_amount;
                $discountArr = Utilities::getDiscount($discountedAmount, $discount, $isPercentage);
                $discountedAmount = $discountArr['amount'];
                $appliedDiscounts[] = [
                    "name" => $promo->title . " Promo",
                    "type" => OrderDiscountType::PROMO->value,
                    "discount" => $promo->discount,
                    "amount" => $discountArr['amount'],
                    "discountedAmount" => $discountArr['discountedAmount']
                ];
            }
        }
        return ["appliedDiscounts" => $appliedDiscounts, "interest" => $interest, "amount" => $discountedAmount];
    }

    public function save($data)
    {
        $order = new Order;
        $order->client_id = $data['clientId'];
        if (isset($data['ownerId'])) {
            $order->owner_id = $data['ownerId'];
            $order->owner_type = $data['ownerType'];
        }
        $order->package_id = $data['packageId'];
        $order->units = $data['units'];
        if (isset($data['balance']) && isset($data['balance'])) {
            $order->amount_payed = $data['amountPayed'];
            $order->balance = $data['balance'];
        }
        $order->amount_payable = $data['amountPayable'];
        $order->unit_price = $data['unitPrice'];
        if (isset($data['promoCodeId'])) $order->promo_code_id = $data['promoCodeId'];
        if (isset($data['interestPercentage'])) $order->interest_percentage = $data['interestPercentage'];
        if (isset($data['interestAmount'])) $order->interest_amount = $data['interestAmount'];
        $order->is_installment = $data['isInstallment'];
        if ($data['isInstallment']) {
            $order->installment_count = $data['installmentCount'];
            $order->amount_per_installment = round($data['amountPayable'] / $data['installmentCount']);
        }
        if (isset($data['isInstallment']) && ($data['isInstallment'] == 1)) $order->installments_payed = 1;
        $order->payment_status_id = $data['paymentStatusId'];
        $order->order_date = $data['orderDate'];
        if (isset($data['paymentDueDate'])) $order->payment_due_date = $data['paymentDueDate'];
        if (isset($data['gracePeriodEndDate'])) $order->grace_period_end_date = $data['gracePeriodEndDate'];
        if (isset($data['paymentPeriodStatusId'])) $order->payment_period_status_id = $data['paymentPeriodStatusId'];
        if (isset($data["type"])) $order->type = $data["type"];

        $order->save();

        return $order;
    }

    public function updateInstallmentCount($order, $count)
    {
        $order->installment_count = $count;
        $order->amount_per_installment = round($order->balance / $count);
        $order->update();
        return $order;
    }

    public function updatePaymentType($order, $isInstallment, $installmentCount = null)
    {
        $order->is_installment = $isInstallment ? 1 : 0;
        if ($isInstallment) {
            $order->installment_count = $installmentCount;
            $order->amount_per_installment = round($order->balance / $installmentCount);
        } else {
            $order->installment_count = null;
            $order->amount_per_installment = null;
        }
        $order->update();
        return $order;
    }

    public function update($data, $order, $payment = null)
    {
        // dd($data);
        if (isset($data['installmentsPayed'])) $order->installments_payed = $data['installmentsPayed'];
        if (isset($data['paymentStatusId'])) $order->payment_status_id = $data['paymentStatusId'];
        if (isset($data['amountPayed'])) {
            $order->amount_payed += $data['amountPayed'];
        }

        $order->balance = $order->amount_payable - $order->amount_payed;
        $balance = $order->balance;

        if ($order->is_installment == 1) {
            $installmentsRemaining = $order->installment_count - $order->installments_payed;

            if ($balance > 0 && $installmentsRemaining == 0) {
                $order->installment_count = $order->installment_count + 1;
                $installmentsRemaining = 1;
            }
        }
        if (isset($data['updateInstallment']) && $balance > 0) {
            // if($payment && $payment->amount < $order->amount_per_installment) {
            //     // CLient made lower than expected payment
            // }
            $order->amount_per_installment = round($balance / $installmentsRemaining, 2);
        }
        // dd($order);

        $order->update();


        return $order;
    }

    public function saveAmountPaid($order, $amount)
    {
        $data['amountPayed'] = $amount;
        $data['balance'] = ($order->is_installment == 1) ? $order->amount_payable - ($order->amount_payed + $amount) : 0;
        $order = $this->update($data, $order);

        return $order;
    }

    public function saveOrderDiscounts($order, $discounts)
    {
        foreach ($discounts as $discount) {
            $orderDiscount = new OrderDiscount;
            $orderDiscount->order_id = $order->id;
            $orderDiscount->type = $discount['type'];
            $orderDiscount->discount = $discount['discount'];
            $orderDiscount->amount = $discount['discountedAmount'];
            $orderDiscount->description = $discount['name'];
            $orderDiscount->save();
        }
    }

    public function getTotalDiscount($order)
    {
        return $order->discounts()->sum('amount');
    }


    public function completeOrder($order, $payment, $clientInvestment = null)
    {
        $contractFileId = null;
        $contractFileObj = null;
        $letterOfHappinessFileId = null;
        $letterOfHappinessFileObj = null;
        $fileService = new FileService;
        $clientInvestmentService = new ClientInvestmentService;
        $clientPackageService = new ClientPackageService;

        // mark the order as complete
        $order->completed = true;
        $order->update();


        $files = [];
        $clientPackage = $clientPackageService->saveClientPackageForOrder($order);

        if ($order->package->type == PackageType::INVESTMENT->value) {
            $clientInvestmentService->start($order->clientInvestment);
        } elseif ($order->package->type == PackageType::BOND->value) {
            app(ClientBondService::class)->start($order->clientBond);
        }

        //if its an upgrade order, 
        if ($order->type == OrderType::UPGRADE->value) {
            $order->upgrade->complete = true;
            $order->upgrade->update();

            $order->upgrade->asset->upgraded = true;
            $order->upgrade->asset->update();
        }

        return $clientPackage;
    }

    public function completeDowngradeOrder($order, $clientPackage)
    {
        $contractFileId = null;
        $contractFileObj = null;
        $letterOfHappinessFileId = null;
        $letterOfHappinessFileObj = null;
        $fileService = new FileService;
        try {
            // generate and save contract
            Helpers::generateContract($order);
            // dd('generate receipt');
            $uploadedContract = "files/contract_{$order->id}.pdf";

            $response = Helpers::moveUploadedFileToCloud(
                $uploadedContract,
                FileTypes::PDF->value,
                $order->client->id,
                FilePurpose::CONTRACT->value,
                "app\Models\Client",
                "client-contracts"
            );

            if ($response['success']) {
                $contractFileId = $response['upload']['file']->id;
                $contractFileObj = $response['upload']['file'];
            }
        } catch (\Exception $e) {
            Utilities::logStuff("Error Occurred while attempting to generate and upload contract.." . $e);
        }
        // generate and save letter of happiness
        try {
            // generate and save contract
            ($order->package->project->project_type_id == ProjectType::land()->id) ?
                Helpers::generateLetterOfHappiness($clientPackage, false) : Helpers::generateHomesLetterOfHappiness($clientPackage);
            // dd('generate receipt');
            $uploadedLetter = "files/letter_of_happiness_{$order->id}.pdf";

            $response = Helpers::moveUploadedFileToCloud(
                $uploadedLetter,
                FileTypes::PDF->value,
                $order->client->id,
                FilePurpose::LETTER_OF_HAPPINESS->value,
                "app\Models\Client",
                "client-letter_of_happiness"
            );
            if ($response['success']) {
                $letterOfHappinessFileId = $response['upload']['file']->id;
                $letterOfHappinessFileObj = $response['upload']['file'];
            }
        } catch (\Exception $e) {
            Utilities::logStuff("Error Occurred while attempting to generate and upload letter of happiness.." . $e);
        }

        // mark the order as complete
        $order->completed = true;
        $order->update();


        // save the clientPackage and return it
        $clientPackageService = new ClientPackageService;
        $files = [];
        if ($contractFileId) $files['contractFileId'] = $contractFileId;
        if ($letterOfHappinessFileId) $files['happinessLetterFileId'] = $letterOfHappinessFileId;
        // dd($files);
        $clientPackage = $clientPackageService->saveClientPackageOrder($order, $files, $clientPackage);


        $fileMeta = ["belongsId" => $clientPackage->id, "belongsType" => "app\Models\ClientPackage"];
        if ($contractFileObj) $fileService->updateFileObj($fileMeta, $contractFileObj);
        if ($letterOfHappinessFileObj) $fileService->updateFileObj($fileMeta, $letterOfHappinessFileObj);

        return $clientPackage;
    }
}
