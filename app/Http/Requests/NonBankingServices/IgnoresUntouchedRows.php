<?php

namespace App\Http\Requests\NonBankingServices;

/**
 * Each page opens with one default row. A company that does not sell this type leaves it as it is, and it must be able
 * to go to the next page: a row nobody filled is not stored, as long as there are no amounts to split on it.
 */
trait IgnoresUntouchedRows
{
	protected function withoutUntouchedRows(array $rows, array $defaultRow, mixed $projection): array
	{
		if (!is_array($projection) || array_filter(array_intersect_key($projection, $this->route('study')->getYearOrMonthIndexes()))) {
			return $rows;
		}
		unset($defaultRow['percentage_payload'], $defaultRow['loan_amounts']);

		return array_values(array_filter($rows, fn ($row) => !is_array($row)
			|| array_filter((array) ($row['percentage_payload'] ?? []))
			|| collect($defaultRow)->contains(fn ($value, $field) => ($row[$field] ?? 0) != $value)));
	}
}
