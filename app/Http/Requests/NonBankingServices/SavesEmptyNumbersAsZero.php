<?php

namespace App\Http\Requests\NonBankingServices;

/**
 * A cleared number arrives as null and its column is NOT NULL, so a new row failed with a 500.
 */
trait SavesEmptyNumbersAsZero
{
	protected function emptyNumbersAsZero(array $rows, array $fields = ['margin_rate', 'grace_period']): array
	{
		foreach ($rows as $index => $row) {
			foreach ($fields as $field) {
				if (is_array($row) && array_key_exists($field, $row) && is_null($row[$field])) {
					$rows[$index][$field] = 0;
				}
			}
		}

		return $rows;
	}
}
