<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\ImplicitRule;

class TotalBreakdownMustBeHundredRule implements ImplicitRule
{
	protected string $errorMessage;
    /**
     * Create a new rule instance.
     *
     * @return void
     */
	protected $formKeyName;
    public function __construct(string $formKeyName, protected string $projectionKeyName)
    {
        $this->formKeyName = $formKeyName;
    }

    /**
     * Determine if the validation rule passes.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @return bool
     */
    public function passes($attribute, $value)
    {
       $study = Request()->route('study') ;
		$items = Request($this->formKeyName);
		$months = $study->getYearOrMonthIndexes();
		// a month with an amount is checked even when every row was deleted: its admin fees were calculated without a loan
		$totals = array_fill_keys(array_keys(array_filter(array_intersect_key((array) Request($this->projectionKeyName), $months))), 0);
		foreach($items as $item){
			foreach(array_intersect_key($item['percentage_payload']??[],$months) as $dateAsIndex => $percentage){
				$totals[$dateAsIndex] = ($totals[$dateAsIndex] ?? 0) + (float) $percentage;
			}
		}
		foreach($totals as $dateAsIndex => $total){
			// the page shows 3 decimals: 25 + 25 + 50 taken from rounded amounts arrives as 100.00000034
			$total = round($total, 3);
			if($total != 100){
				$this->errorMessage= __('The percentages for :month must add up to 100%. They add up to :total% now.',[
					'month'=>str_replace('`',' ',$months[$dateAsIndex]),
					'total'=>$total
				]);
				return false ;
			}
		}
		return true ;
    }

    /**
     * Get the validation error message.
     *
     * @return string
     */
    public function message()
    {
        return $this->errorMessage;
    }
}
