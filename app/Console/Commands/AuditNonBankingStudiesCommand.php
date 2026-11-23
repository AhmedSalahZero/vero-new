<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\NonBankingService\Study;
use App\Models\User;
use App\Services\NonBanking\StudyAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * * فحص الدراسات قبل ما العميل يشوفها: كل سطر في Cash In/Out وقائمة الدخل قصاد الأرقام المتخزنة اللي الـ Net Cash
 * * والضريبة والميزانية ماشيين بيها ، والميزانية متزنة ، وكشف الـ ODA والكاش من شهر لشهر (App\Services\NonBanking\
 * * StatementChecks). مبيحفظش حاجة: كل دراسة في transaction بيترجع.
 * *   php artisan non-banking:audit                                  (كل الدراسات ، mode stored و pages)
 * *   php artisan non-banking:audit --study=163 --mode=recalculate   (كأن كل الصفحات اتحفظت)
 * *   php artisan non-banking:audit --company=140 --json=storage/app/audit.json
 * * مثال: دراسة 163 قبل إصلاح التوريق كانت هتطلع FAIL في mode stored: الـ Net Cash أقل من الصفحة بـ 160,919,916.48 من
 * * ديسمبر 2027 ، والسطر "Securitization net present value" صفحته 513,198,001.78 والمتخزن 0.
 */
class AuditNonBankingStudiesCommand extends Command
{
	protected $signature = 'non-banking:audit
		{--study=* : only these study ids}
		{--company= : only the studies of this company}
		{--mode=* : stored (what the client sees now), pages (after the income statement is opened), recalculate (after every page is saved); default stored and pages}
		{--json= : write every finding to this file}';

	protected $description = 'Check every non-banking statement against the stored figures the other statements use, without saving anything';

	public function handle(): int
	{
		$modes = $this->option('mode') ?: ['stored', 'pages'];
		if ($unknown = array_diff($modes, StudyAudit::MODES)) {
			$this->error('Unknown mode: '.implode(', ', $unknown).' (use '.implode(', ', StudyAudit::MODES).').');

			return self::INVALID;
		}
		$query = Study::query()->orderBy('id');
		if ($this->option('study')) {
			$query->whereIn('id', array_map('intval', (array) $this->option('study')));
		}
		if ($this->option('company') !== null) {
			$query->where('company_id', (int) $this->option('company'));
		}
		if ($user = User::query()->first()) {
			Auth::setUser($user);   // the statements' controllers expect a signed-in user
		}

		$results = [];
		foreach ($query->pluck('id') as $studyId) {
			foreach ($modes as $mode) {
				$results[] = $this->audit((int) $studyId, $mode);
				gc_collect_cycles();
			}
		}

		$this->table(['study', 'company', 'mode', 'result', 'balance sheet', 'net cash', 'cash lines', 'income lines', 'tax base', 'ODA / cash', 'coverage', 'to review'], array_map(fn (array $result) => $this->row($result), $results));
		$failed = count(array_filter($results, fn (array $result) => in_array($result['status'], ['FAIL', 'failed'], true)));
		$this->line(count($results).' checks, '.$failed.' failed. Nothing was saved.');
		if ($path = $this->option('json')) {
			file_put_contents($path, json_encode(['generated_at' => now()->toIso8601String(), 'studies' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
			$this->line("Every finding is in {$path}.");
		}

		return $failed ? self::FAILURE : self::SUCCESS;
	}

	/** @return array{study: int, company: ?int, mode: string, status: string, note: ?string, findings: list<array>} */
	private function audit(int $studyId, string $mode): array
	{
		$study = Study::find($studyId);
		$company = $study ? Company::find($study->company_id) : null;
		$result = ['study' => $studyId, 'company' => $study?->company_id, 'mode' => $mode];
		if (! $company) {
			return $result + ['status' => 'skipped', 'note' => 'its company was deleted (non-banking:prune-deleted-companies)', 'findings' => []];
		}
		try {
			return $result + StudyAudit::run($study, $company, $mode);
		} catch (Throwable $e) {
			return $result + ['status' => 'failed', 'note' => $e->getMessage(), 'findings' => []];
		}
	}

	/** @return list<string> one row of the report */
	private function row(array $result): array
	{
		$findings = $result['findings'];
		$of = fn (string ...$checks) => array_values(array_filter($findings, fn (array $f) => in_array($f['check'], $checks, true) && $f['severity'] === 'error'));
		$months = function (array $found): string {
			if (! $found) {
				return '—';
			}
			$worst = array_reduce($found, fn (?array $carry, array $f) => $carry === null || abs((float) $f['difference']) > abs((float) $carry['difference']) ? $f : $carry);

			return 'from month '.min(array_column($found, 'month')).', worst '.number_format((float) $worst['difference'], 2);
		};
		$lines = function (array $found): string {
			$names = array_values(array_unique(array_column($found, 'line')));

			return $names ? count($names).': '.implode(', ', array_slice($names, 0, 3)).(count($names) > 3 ? ', …' : '') : '—';
		};
		$review = count(array_filter($findings, fn (array $f) => $f['severity'] === 'review'));

		return [
			$result['study'], $result['company'] ?? '—', $result['mode'],
			$result['status'].($result['note'] ? ': '.$result['note'] : ''),
			$months($of('balance_sheet')), $months($of('net_cash')),
			$lines($of('cash_line')), $lines($of('income_line')),
			$months($of('tax_base')), (string) (count($of('oda', 'cash_chain')) ?: '—'),
			$lines($of('coverage')), (string) ($review ?: '—'),
		];
	}
}
