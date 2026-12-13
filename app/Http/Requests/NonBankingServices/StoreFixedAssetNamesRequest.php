<?php

namespace App\Http\Requests\NonBankingServices;

use App\Rules\UniqueToCompanyRule;

class StoreFixedAssetNamesRequest extends StoreNamesRequest
{
    public function rules()
    {
        return [
            'fixedAssetNames.*.name'=>['required',new UniqueToCompanyRule('FixedAssetName','name',$this->id,__('This Name Already Exist'),'\App\Models\NonBankingService\\')],
        ];
    }
}
