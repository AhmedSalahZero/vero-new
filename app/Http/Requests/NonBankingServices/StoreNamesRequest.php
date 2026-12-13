<?php

namespace App\Http\Requests\NonBankingServices;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The company's lists (products, branches, expense names ...): every row needs a name. An empty one showed the user a
 * database error when it was added, and was saved as an empty name when it was edited.
 */
class StoreNamesRequest extends FormRequest
{
    private const NAME_COLUMNS = [
        'leasingCategories' => 'title',
        'existingBranches' => 'title',
        'microfinanceProducts' => 'title',
        'consumerfinanceProducts' => 'title',
        'expenseNames' => 'name',
        'fixedAssetNames' => 'name',
        'positions' => 'name',
    ];

    // one clear message at a time
    protected $stopOnFirstFailure = true;

    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        $rules = [];
        foreach (self::NAME_COLUMNS as $list => $column) {
            $rules[$list.'.*.'.$column] = ['required'];
        }

        return $rules;
    }

    public function messages()
    {
        return array_fill_keys(
            array_map(fn (string $list, string $column) => $list.'.*.'.$column.'.required', array_keys(self::NAME_COLUMNS), self::NAME_COLUMNS),
            __('Row :position: please enter the name.')
        );
    }
}
