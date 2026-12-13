<?php

namespace App\Http\Requests\NonBankingServices;

use App\Models\NonBankingService\DirectFactoringBreakdown;
use App\Rules\DirectFactoringBreakdownRule;
use App\Rules\TotalBreakdownMustBeHundredRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreDirectFactoringRevenueStreamRequest extends FormRequest
{
	use SavesEmptyNumbersAsZero, IgnoresUntouchedRows;

	// one clear message at a time
	protected $stopOnFirstFailure = true;

	protected string $errorMessage ;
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
		$this->merge(['directFactoringBreakdowns' => $this->withoutUntouchedRows(
			$this->emptyNumbersAsZero((array) $this->input('directFactoringBreakdowns', [])),
			DirectFactoringBreakdown::getRow(null, [], factoringDueInDays()),
			$this->input('directFactoringRevenueProjectionByCategory.direct_factoring_transactions_projections'),
		)]);
	}

    public function rules()
    {
		

        return [
            'total_must_be_hundred'=>[new TotalBreakdownMustBeHundredRule('directFactoringBreakdowns', 'directFactoringRevenueProjectionByCategory.direct_factoring_transactions_projections')],
			'direct_factoring_breakdown_rules'=>[new DirectFactoringBreakdownRule],
        ];
    }
}
