<?php

namespace app\Http\Controllers\Client;

use app\Http\Controllers\Controller;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

use app\Http\Resources\ClientBriefResource;
use app\Http\Resources\ClientResource;
use app\Http\Resources\ClientNextOfKinResource;
use app\Http\Resources\ClientReferralEarningResource;

use app\Http\Requests\Client\AddNextOfKin;
use app\Http\Requests\Client\UpdateClient;

use app\Services\ClientService;
use app\Services\FileService;

use app\Models\Client;

use app\Enums\FilePurpose;
use app\Enums\UserType;
use app\Utilities;

class ClientController extends Controller
{
    private $clientService;
    private $fileService;

    public function __construct()
    {
        $this->clientService = new ClientService;
        $this->fileService = new FileService;
    }

    public function update(UpdateClient $request)
    {
        try{
            DB::beginTransaction();
            $data = $request->validated();
            if(count($data) == 0) return Utilities::error402(' enter at least one valid field');
            $oldPhotoId = null;
            if($request->hasFile('photo')) {
                $purpose = FilePurpose::CLIENT_PROFILE_PHOTO->value;
                if(Auth::guard('client')->user()->photo_id) $oldPhotoId = Auth::guard('client')->user()->photo_id;
                $res = $this->fileService->save($request->file('photo'), 'image', Auth::guard('client')->user()->id, $purpose, Client::$userType, 'client-profile-photos');
                if($res['status'] != 200) {
                    DB::rollBack();
                    return Utilities::error402('Sorry Photo could not be uploaded '.$res['message']);
                }

                $data['photoId'] = $res['file']->id;
                $fileMeta = ["belongsId"=>Auth::guard('client')->user()->id, "belongsType"=>"app\Models\Client"];
                $this->fileService->updateFileObj($fileMeta, $res['file']);
            }
            $oldIdentificationPhotoId = null;
            if($request->hasFile('identificationPhoto')) {
                $purpose = FilePurpose::CLIENT_IDENTIFICATION_PHOTO->value;
                if(Auth::guard('client')->user()->clientIdentification) $oldIdentificationPhotoId = Auth::guard('client')->user()->clientIdentification->file_id;
                $res = $this->fileService->save($request->file('identificationPhoto'), 'image', Auth::guard('client')->user()->id, $purpose, Client::$userType, 'client-identification-photos');
                if($res['status'] != 200) {
                    DB::rollBack();
                    return Utilities::error402('Sorry, the ID photo could not be uploaded '.$res['message']);
                }

                $data['identificationFileId'] = $res['file']->id;
                $fileMeta = ["belongsId"=>Auth::guard('client')->user()->id, "belongsType"=>"app\Models\Client"];
                $this->fileService->updateFileObj($fileMeta, $res['file']);
            }

            $client = $this->clientService->update($data, Auth::guard('client')->user());

            DB::commit();

            // Remove the replaced photos only once the new ones are saved, so a failure can't leave the
            // profile pointing at a deleted file. A failed cleanup is logged and doesn't fail the update.
            foreach ([$oldPhotoId, $oldIdentificationPhotoId] as $oldFileId) {
                if (!$oldFileId) continue;
                try {
                    $this->fileService->deleteFile($oldFileId);
                } catch (\Throwable $e) {
                    Utilities::logStuff("Could not delete replaced file " . $oldFileId . ": " . $e->getMessage());
                }
            }

            // Return the profile as saved (the ID relation may have been cached before the update)
            $client->unsetRelation('clientIdentification')->unsetRelation('photo');
            return Utilities::okay("Profile Updated Successfully", new ClientBriefResource($client));
        }catch(\Exception $e){
            DB::rollBack();
            return Utilities::error($e, 'An error occurred while trying to Perform this operation, Please try again later or contact support');
        }
    }

    public function profile()
    {
        return Utilities::ok(new ClientBriefResource(Auth::guard("client")->user()));
    }

    public function addNextOfKin(AddNextOfKin $request)
    {
        try{
            $data = $request->validated();
            $data['clientId'] = Auth::guard('client')->user()->id;
            $kin = $this->clientService->updateNextOfKin($data);
            return Utilities::okay("next of Kin added Successfully", new ClientNextOfKinResource($kin));
        }catch(\Exception $e){
            return Utilities::error($e, 'An error occurred while trying to perform this operation, Please try again later or contact support');
        }
    }

    public function generateRefererCode(Request $request)
    {
        $code = Auth::guard('client')->user()->referer_code;
        if(!$code) {
            $code = Utilities::generateRefererCode(UserType::CLIENT->value);

            $client = $this->clientService->update(['refererCode' => $code], Auth::guard('client')->user());
        }

        return Utilities::ok($code);
    }

    public function referralEarnings(Request $request)
    {
        $earnings = $this->clientService->referralEarnings(Auth::guard('client')->user()->id);

        return Utilities::ok(ClientReferralEarningResource::collection($earnings));
    }
}
