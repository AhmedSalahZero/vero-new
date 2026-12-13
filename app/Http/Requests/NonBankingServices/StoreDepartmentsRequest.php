<?php

namespace App\Http\Requests\NonBankingServices;

class StoreDepartmentsRequest extends StoreNamesRequest
{
    public function rules()
    {
        return ['name' => ['required']] + parent::rules();
    }

    public function messages()
    {
        return [
            'name.required' => __('Please enter the department name.'),
            'positions.*.name.required' => __('Row :position: please enter the position name.'),
        ] + parent::messages();
    }
}
