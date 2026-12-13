<?php

namespace App\Http\Requests\NonBankingServices;

use App\Models\NonBankingService\ReverseFactoringBreakdown;
use App\Rules\ReverseFactoringBreakdownRule;
use App\Rules\TenorMustBeFilledRule;
use App\Rules\TotalBreakdownMustBeHundredRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreReverseFactoringRevenueStreamRequest extends FormRequest
{
	use SavesEmptyNumbersAsZero, IgnoresUntouchedRows;

	// one clear message at a time
	protected $stopOnFirstFailure = true;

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
		$this->merge(['reverseFactoringBreakdowns' => $this->withoutUntouchedRows(
			$this->emptyNumbersAsZero((array) $this->input('reverseFactoringBreakdowns', [])),
			ReverseFactoringBreakdown::getRow(null, [], reverseFactoringSelector()),
			$this->input('reverseFactoringRevenueProjectionByCategory.reverse_factoring_transactions_projections'),
		)]);
	}

    public function rules()
    {
         return [
            'tenor'=>[new TenorMustBeFilledRule('reverseFactoringBreakdowns')],
            'total_must_be_hundred'=>[new TotalBreakdownMustBeHundredRule('reverseFactoringBreakdowns', 'reverseFactoringRevenueProjectionByCategory.reverse_factoring_transactions_projections')],
			'category'=>[new ReverseFactoringBreakdownRule()]
        ];
    }
}
