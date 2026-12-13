<?php

namespace App\Rules;

use App\Models\NonBankingService\Expense;
use App\Models\NonBankingService\Study;
use Carbon\Carbon;
use Illuminate\Contracts\Validation\Rule;

/**
 * A row with a missing or wrong value stopped the save with a server error, or was saved and then counted in the wrong
 * months: an empty end date ended the expense in the first operation month.
 */
class ExpenseRowsCanBeCalculatedRule implements Rule
{
    /** what the user types in each tab */
    private const AMOUNT_COLUMNS = [
        'percentage_of_sales' => 'monthly_percentage',
        'cost_per_unit' => 'monthly_cost_of_unit',
        'expense_per_employee' => 'monthly_cost_of_unit',
    ];

    protected string $failedMessage = '';

    public function __construct(protected Study $study, protected string $tableId)
    {
    }

    public function passes($attribute, $value)
    {
        foreach (array_values((array) $value) as $index => $row) {
            $problem = $this->problemOf((array) $row);
            if ($problem) {
                $this->failedMessage = __($problem, [
                    'tab' => getTypesForValuesForNonBanking()[$this->tableId]['title'],
                    'row' => $index + 1,
                    'start' => Carbon::parse($this->study->getStudyStartDate())->format('m/Y'),
                    'end' => Carbon::parse($this->study->getStudyEndDate())->format('m/Y'),
                ]);

                return false;
            }
        }

        return true;
    }

    protected function problemOf(array $row): ?string
    {
        if (empty($row['expense_name_id'])) {
            // the page empties the name when the category changes, and a row without a name is not saved
            $hasAmount = ($row[self::AMOUNT_COLUMNS[$this->tableId] ?? 'amount'] ?? 0) != 0;

            return $hasAmount ? ':tab, row :row: please choose the expense name.' : null;
        }
        $start = Expense::monthIndexOfRow($row, 'start_date', $this->study);
        $end = Expense::monthIndexOfRow($row, 'end_date', $this->study);
        if ($this->isOutsideTheStudy($start, $row['kept_start_date'] ?? null) || $this->isOutsideTheStudy($end, $row['kept_end_date'] ?? null)) {
            return ':tab, row :row: please choose dates between :start and :end.';
        }
        if (empty($row['expense_category'])) {
            return ':tab, row :row: please choose the expense category.';
        }
        if ($this->tableId === 'one_time_expense') {
            if (is_null($start)) {
                return ':tab, row :row: please choose the date.';
            }

            return ($row['amortization_months'] ?? 0) < 1 ? ':tab, row :row: please enter at least 1 amortization month.' : null;
        }
        if (is_null($start) || is_null($end)) {
            return ':tab, row :row: please choose the start and end dates.';
        }
        if ($start > $end) {
            return ':tab, row :row: the start date must not be after the end date.';
        }
        if ($this->tableId === 'percentage_of_sales' && empty($row['percentage_of'])) {
            return ':tab, row :row: please choose what the percentage is taken of.';
        }

        return null;
    }

    /** a month after the end is fine only when the row kept it from before the study was shortened */
    protected function isOutsideTheStudy(?int $monthIndex, mixed $keptMonth): bool
    {
        return ! is_null($monthIndex) && ($monthIndex < 0 || ($monthIndex > $this->study->getStudyEndDateAsIndex() && $monthIndex !== (int) $keptMonth));
    }

    public function message()
    {
        return $this->failedMessage;
    }
}
