<?php

namespace App\Http\Requests\NonBankingServices;

use Illuminate\Foundation\Http\FormRequest;

class StorePortfolioMortgageRevenueStreamRequest extends FormRequest
{
	use SavesEmptyNumbersAsZero;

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
		$this->merge(['portfolioMortgageRevenueProjectionByCategories' => $this->emptyNumbersAsZero((array) $this->input('portfolioMortgageRevenueProjectionByCategories', []))]);
	}

    public function rules()
    {
		
		
        return [
            ''
        ];
    }
}
