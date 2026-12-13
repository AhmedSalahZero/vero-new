<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\ImplicitRule;

/**
 * A loan without months has no installments: the calculation failed, or gave the row no loans at all.
 */
class TenorMustBeFilledRule implements ImplicitRule
{
    public function __construct(protected string $formKeyName)
    {
    }

    public function passes($attribute, $value)
    {
        foreach ((array) request($this->formKeyName, []) as $row) {
            if (($row['tenor'] ?? 0) < 1) {
                return false;
            }
        }

        return true;
    }

    public function message()
    {
        return __('Please enter a tenor of at least 1 month for every row.');
    }
}
