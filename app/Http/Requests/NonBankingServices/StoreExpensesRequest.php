<?php

namespace App\Http\Requests\NonBankingServices;

use App\Rules\ExpenseRowsCanBeCalculatedRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreExpensesRequest extends FormRequest
{
    use SavesEmptyNumbersAsZero;

    // one clear message at a time
    protected $stopOnFirstFailure = true;

    public function authorize()
    {
        return true;
    }

    public function prepareForValidation(): void
    {
        foreach (array_keys(getTypesForValuesForNonBanking()) as $tableId) {
            $table = $this->input($tableId);
            if (isset($table['sub_items'])) {
                $table['sub_items'] = $this->emptyNumbersAsZero((array) $table['sub_items'], ['vat_rate', 'withhold_tax_rate']);
                $this->merge([$tableId => $table]);
            }
        }
    }

    public function rules()
    {
        $rules = [];
        foreach (array_keys(getTypesForValuesForNonBanking()) as $tableId) {
            $rules[$tableId.'.sub_items'] = [new ExpenseRowsCanBeCalculatedRule($this->route('study'), $tableId)];
        }

        return $rules;
    }
}
