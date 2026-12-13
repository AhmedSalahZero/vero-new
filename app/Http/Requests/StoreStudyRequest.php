<?php

namespace App\Http\Requests;

use App\Rules\AtLeastOneRevenueMustBeSelectedRule;
use App\Rules\DateMustBeGreaterThanOrEqualDate;
use Illuminate\Foundation\Http\FormRequest;

class StoreStudyRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    public function prepareForValidation(): void
    {
        $rates = $this->only([
            'corporate_taxes_rate', 'salary_taxes_rate', 'social_insurance_rate', 'revenue_multiplier', 'ebitda_multiplier',
            'shareholder_equity_multiplier', 'cost_of_equity_rate', 'perpetual_growth_rate',
        ]);
        $this->merge(array_map(fn ($rate) => $rate ?? 0, $rates));
    }

    public function messages()
    {
        return ['name.required' => __('Please enter the study name.')];
    }

    public function rules()
    {
		$operationStartDate = $this->get('operation_start_date').'-01';
		$studyStartDate = $this->get('study_start_date').'-01';
		
        return [
           'name'=>['required'],
           'study_start_date'=>['required',new DateMustBeGreaterThanOrEqualDate($operationStartDate,$studyStartDate,__('Operation Date Must Be Greater Than Or Equal Study Start Date'))],

        ];
    }
}
