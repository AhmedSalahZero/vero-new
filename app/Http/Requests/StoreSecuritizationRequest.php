<?php

namespace App\Http\Requests;

use App\Models\NonBankingService\Study;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;

class StoreSecuritizationRequest extends FormRequest
{
	// one clear message at a time
	protected $stopOnFirstFailure = true;

	private const DATE_COLUMNS = ['disbursement_date', 'securitization_date'];

	/**
	 * * الوصول للدراسة بيتأكد منه الـ middleware بتاع الـ route (الشركة والدراسة تبعها).
	 */
	public function authorize(): bool
	{
		return true;
	}

	/**
	 * * الشهرين لازم يكونوا بين بداية الدراسة ونهايتها. دراسة اتقصّرت بتفضل محتفظة بصفوفها اللي بعد النهاية الجديدة ،
	 * * فالصف اللي شهوره ماتغيرتش بيتقبل زي ما هو. والفاضي مسموح زي ما كان (الموديل بيتجاهل الصف ده).
	 */
	public function rules(): array
	{
		/** @var Study $study */
		$study = $this->route('study');
		$lastMonth = $study->getStudyEndDateAsIndex();
		$savedRows = $study->securitizations()->get()->keyBy('id');
		$rules = ['securitizations' => ['nullable', 'array']];
		foreach ((array) $this->input('securitizations', []) as $index => $row) {
			foreach (self::DATE_COLUMNS as $column) {
				$savedMonth = $savedRows->get($row['id'] ?? 0)?->{$column};
				$rules["securitizations.$index.$column"] = ['bail', 'nullable', 'date_format:Y-m', function (string $attribute, string $value, \Closure $fail) use ($study, $lastMonth, $savedMonth, $index) {
					$month = $study->getMonthIndexFromStudyStart($value.'-01');
					if (($month < 0 || $month > $lastMonth) && (is_null($savedMonth) || $month !== (int) $savedMonth)) {
						$fail(__('Row :row: please choose dates between :start and :end.', [
							'row' => (int) $index + 1,
							'start' => Carbon::make($study->getStudyStartDate())->format('m/Y'),
							'end' => Carbon::make($study->getStudyEndDate())->format('m/Y'),
						]));
					}
				}];
			}
		}

		return $rules;
	}

	public function messages(): array
	{
		$message = __('Row :position: please enter the month like this: 2026-05.');

		return array_merge(...array_map(fn (string $column) => ["securitizations.*.$column.date_format" => $message], self::DATE_COLUMNS));
	}
}
