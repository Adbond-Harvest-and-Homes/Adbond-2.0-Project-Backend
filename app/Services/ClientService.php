<?php

namespace app\Services;

use app\Exceptions\UserNotFoundException;

use Carbon\Carbon;
use PDF;

use Illuminate\Support\Facades\DB;

use app\Jobs\GenerateContract;
use app\Jobs\GenerateMOU;
use app\Jobs\GenerateReceipt;

use app\Services\AgeGroupService;
use app\Services\PackageService;
use app\Services\ClientPackageService;

use app\Models\Client;
use app\Models\Offer;
use app\Models\ClientNextOfKin;
use app\Models\ClientSummaryView;
use app\Models\ClientCommissionEarning;
use app\Models\ClientIdentification;

use app\Exports\ClientExport;

use app\Enums\KYCStatus;
use app\Enums\ActiveToggle;
use app\Enums\ClientPackageOrigin;
use app\Helpers;

/**
 * client service class
 */
class ClientService
{
    public $count = false;
    public $active = null;
    public $user = null;

    public function getClient($id, $with=[])
    {
        $query = Client::with($with)->where("id", $id);
        if ($this->user !== null) {
            $query->where('referer_id', $this->user->id)->where('referer_type', $this->user::class);
        }
        return $query->first();
    }

    public function getClientByEmail($email, $with=[])
    {
        return Client::with($with)->where('email', $email)->first();
    }

    public function getClientByReferralCode($code)
    {
        return Client::where("referer_code", $code)->first();
    }

    public function getClientByProvider($provider_name, $provider_id)
    {
        return Client::where('provider_name', $provider_name)->where('provider_id', $provider_id)->first();
    }

    public function getClients()
    {
        $query = Client::orderBy('created_at', 'DESC');
        if ($this->user !== null) {
            $query->where('referer_id', $this->user->id)->where('referer_type', $this->user::class);
        }
        return $query->get();
    }

    public function clients($with=[], $offset=0, $perPage=null)
    {
        $query = Client::with($with);
        if($this->active !== null) {
            $query = ($this->active) ? $query->where("activated", 1) : $query->where("activated", 0);
        }
        if($this->count) return $query->count();
        $query = $query->orderBy("created_at", "DESC")->offset($offset);
        return ($perPage) ? $query->limit($perPage)->get() : $query->get();
    }

    public function searchClients($string)
    {
        return Client::where('firstname', 'like', '%'.$string.'%')->orWhere('lastname', 'like', '%'.$string.'%')->get();
    }

    public function filter($filter, $with=[], $offset=0, $perPage=null)
    {
        $query = Client::with($with);
        if ($this->user !== null) {
            $query->where('referer_id', $this->user->id)->where('referer_type', $this->user::class);
        }
        if(isset($filter['text'])) {
            $query = $query->where(function($q) use($filter) { 
                $q->where("firstname", "LIKE", "%".$filter['text']."%")->orWhere("lastname", "LIKE", "%".$filter['text']."%")
                ->orWhere("email", "LIKE", "%".$filter['text']."%");
            });
        }
        if(isset($filter['date'])) $query = $query->whereDate("created_at", $filter['date']);
        if(isset($filter['status'])) $query = ($filter['status'] == ActiveToggle::ACTIVE->value) ? $query->where("activated", true) : $query->where("activated", false);
        if($this->count) return $query->count();
        return $query->orderBy("created_at", "DESC")->offset($offset)->limit($perPage)->get();
    }

    public function summary()
    {
        if ($this->user !== null) {
            $clientQuery = $this->user->clients();

            $totalClients = (clone $clientQuery)->count();
            $activeClients = (clone $clientQuery)->where('activated', 1)->count();
            $inactiveClients = (clone $clientQuery)->where('activated', 0)->count();
            $purchasingClients = (clone $clientQuery)->whereHas('assets')->count();
            $newClients = (clone $clientQuery)->whereYear('created_at', now()->year)
                                              ->whereMonth('created_at', now()->month)
                                              ->count();

            return (object) [
                'total_clients' => $totalClients,
                'active_clients' => $activeClients,
                'inactive_clients' => $inactiveClients,
                'purchasing_clients' => $purchasingClients,
                'new_clients' => $newClients
            ];
        }

        return ClientSummaryView::first();
    }

    public function totalClients()
    {
        return Client::count();
    }

    public function save($data)
    {
        $client = new Client;
        if(isset($data['title'])) $client->title = $data['title'];
        $client->firstname = $data['firstname'];
        $client->lastname = $data['lastname'];
        $client->email = $data['email'];
        $client->password =  bcrypt($data['password']);
        $client->email_verified_at = $data['emailVerifiedAt'];
        if(isset($data['othernames'])) $client->othernames = $data['othernames'];
        if(isset($data['photoId'])) $client->photo_id = $data['photoId'];
        if(isset($data['gender'])) $client->gender = $data['gender'];
        if(isset($data['phoneNumber'])) $client->phone_number = $data['phoneNumber'];
        if(isset($data['address'])) $client->address = $data['address'];
        if(isset($data['countryId'])) $client->country_id = $data['countryId'];
        if(isset($data['stateId'])) $client->state_id = $data['stateId'];
        if(isset($data['ageGroupId'])) $client->age_group_id = $data['ageGroupId'];
        if(isset($data['refererId'])) $client->referer_id = $data['refererId'];
        if(isset($data['refererType'])) $client->referer_type = $data['refererType'];
        if(isset($data['marital_status'])) $client->marital_status = $data['maritalStatus'];
        if(isset($data['employment_status'])) $client->employment_status = $data['employmentStatus'];
        if(isset($data['occupation'])) $client->occupation = $data['occupation'];
        if(isset($data['postalCode'])) $client->postal_code = $data['postalCode'];
        $client->save();
        return $client;
    }

    public function update($data, $client)
    {
        if(isset($data['identificationId'])) {
            $clientIdentification = $client->clientIdentification;
            if(!$clientIdentification) $clientIdentification = new ClientIdentification;
            $clientIdentification->client_id = $client->id;
            $clientIdentification->identification_id = $data['identificationId'];
            $clientIdentification->file_id = $data['identificationFileId'];
            $clientIdentification->save();

            if(!$client->client_identification_id) $client->client_identification_id = $clientIdentification->id;
        }

        if(isset($data['title'])) $client->title = $data['title'];
        if(isset($data['firstname'])) $client->firstname = $data['firstname'];
        if(isset($data['lastname'])) $client->lastname = $data['lastname'];
        if(isset($data['othernames'])) $client->othernames = $data['othernames'];
        // if(isset($data['email'])) $client->email = $data['email'];
        if(isset($data['photoId'])) $client->photo_id = $data['photoId'];
        if(isset($data['gender'])) $client->gender = $data['gender'];
        if(isset($data['phoneNumber'])) $client->phone_number = $data['phoneNumber'];
        if(isset($data['address'])) $client->address = $data['address'];
        if(isset($data['countryId'])) $client->country_id = $data['countryId'];
        if(isset($data['stateId'])) $client->state_id = $data['stateId'];
        // if(isset($data['referer_id'])) $client->referer_id = $data['referer_id'];
        if(isset($data['maritalStatus'])) $client->marital_status = $data['maritalStatus'];
        if(isset($data['employmentStatus'])) $client->employment_status = $data['employmentStatus'];
        if(isset($data['occupation'])) $client->occupation = $data['occupation'];
        // if(isset($data['identificationId'])) $client->identification_id = $data['identificationId'];
        // /if(array_key_exists('occupation', $data));
        if(isset($data['postalCode'])) $client->postal_code = $data['postalCode'];
        if(isset($data['ageGroupId'])) $client->age_group_id = $data['ageGroupId'];
        if(isset($data['refererCode'])) $client->referer_code = $data['refererCode'];
        if(isset($data['kycStatus'])) $client->kyc_status = $data['kycStatus'];
        if(isset($data['dob'])) {
            $ageGroupService = new AgeGroupService;
            $ageGroup = $ageGroupService->getGroupFromDob($data['dob']);
            if($ageGroup) $client->age_group_id = $ageGroup->id;
            $client->dob = $data['dob'];
        }
        $client->update();


        //Check and update the kyc status
        if($client->kyc_status == KYCStatus::NOTSTARTED->value || $client->kyc_status == KYCStatus::STARTED->value) {
            if(Helpers::kycCompleted($client)) {
                $client->kyc_status = KYCStatus::COMPLETED->value;
                $client->update();
            }elseif(Helpers::kycStarted($client)) {
                $client->kyc_status = KYCStatus::STARTED->value;
                $client->update();
            }
        }

        // Receipts and contracts are generated when KYC completes; a failure there must not fail the profile update.
        if($client->kyc_status == KYCStatus::COMPLETED->value) {
            try {
                $this->uploadDocs($client);
            } catch (\Throwable $e) {
                \app\Utilities::logStuff("Could not queue documents for client " . $client->id . " after KYC completed: " . $e->getMessage() . " in " . $e->getFile() . " at Line " . $e->getLine());
            }
        }
        
        return $client;
    }

    public function changePassword($password, $client)
    {
        $client->password =  bcrypt($password);
        $client->update();
    }

    public function updateEmail($client, $email)
    {
        $client->email = $email;
        $client->email_verified_at = null;
        $client->update();
        return $client;
    }

    public function uploadDocs($client)
    {
        $paymentService = new PaymentService;
        $clientPackageService = new ClientPackageService;
        //upload receipts
        $payments = $paymentService->getClientPayments($client->id);
        if($payments->count() > 0) {
            foreach($payments as $payment) {
                if(!$payment->receipt_file_id) {
                    GenerateReceipt::dispatch($payment->id, false);
                    // $paymentService->uploadReceipt($payment, $client);
                    // $payment->docs_uploaded == 1;
                    // $payment->update();
                }
            }
        }

        $assets = $clientPackageService->clientAssets($client->id);
        if($assets->count() > 0) {
            foreach($assets as $asset) {
                switch($asset->purchase_type) {
                    case ClientPackageOrigin::ORDER->value : 
                        $isOffer = ($asset->purchase_type == Offer::$type);
                        GenerateContract::dispatch($asset->id, $isOffer, false);
                        break;
                    case ClientPackageOrigin::INVESTMENT->value : 
                        if($asset?->purchase) GenerateMOU::dispatch($asset->purchase_id, false);
                        break;
                }
            }
        }
    }

    public function saveGoogleUser($data)
    {
        $client = new Client;
        $name = explode(' ', $data['name']);
        $client->firstname = $name[0];
        if(isset($name[1])) $client->lastname = $name[1];
        $client->email = $data['email'];
        $client->provider_id = $data['provider_id'];
        $client->provider_name = $data['provider_name'];
        $client->activated = 1;
        $client->email_verified_at = Carbon::now();
        $client->save();
        return $client;
    }

    public function delete($client)
    {
        $client->delete();
    }



    public function updateNextOfKin($data)
    {
        $kin = (isset($data['kin'])) ? $data['kin'] : new ClientNextOfKin;
        $kin->client_id = $data['clientId'];
        if(isset($data['title'])) $kin->title = $data['title'];
        $kin->firstname = $data['firstname'];
        $kin->lastname = $data['lastname'];
        $kin->phone_number = $data['phoneNumber'];
        $kin->relationship = $data['relationship'];
        if(isset($data['gender'])) $kin->gender = $data['gender'];
        if(isset($data['email'])) $kin->email = $data['email'];
        if(isset($data['address'])) $kin->address = $data['address'];
        if(isset($data['countryId'])) $kin->country_id = $data['countryId'];
        if(isset($data['stateId'])) $kin->state_id = $data['stateId'];
        $kin->save();
        return $kin;
    }

    public function referralEarnings($clientId)
    {
        return ClientCommissionEarning::where("client_id", $clientId)->get();
    }

    public function exportToPDF($clients, $headingConfig = null)
    {
        $export = new ClientExport($clients, $headingConfig);
        $data = [
            'headings' => $export->headings(),
            'mappedData' => $clients->map(function ($client) use ($export) {
                return $export->map($client);
            })
        ];

        $pdf = PDF::loadView('exports.pdf.clients', $data);
        return $pdf->download('clients-' . now()->format('Y-m-d') . '.pdf');
    }

}