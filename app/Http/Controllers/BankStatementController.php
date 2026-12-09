<?php

namespace App\Http\Controllers;

use App\Exports\Statements\BankStatementExport;
use App\Models\AccountType;
use App\Models\CleanOverdraft;
use App\Models\Company;
use App\Models\Currency;
use App\Models\CurrentAccountBankStatement;
use App\Models\FinancialInstitution;
use App\Models\FinancialInstitutionAccount;
use App\Models\FullySecuredOverdraft;
use App\Models\LetterOfGuaranteeIssuance;
use App\Models\OverdraftAgainstAssignmentOfContract;
use App\Models\OverdraftAgainstCommercialPaper;
use App\Models\TimeOfDeposit;
use App\Services\Api\CashExpenseOdooService;
use App\Services\Api\LetterOfGuaranteeService;
use App\Traits\GeneralFunctions;
use Carbon\Carbon;
use Illuminate\Container\Container;


use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BankStatementController
{
    use GeneralFunctions;

    public function index(Company $company, Request $request)
    {
        $selectedAccountTypeName = $request->get('accountType');
        $selectedCurrency  = $request->get('currency');
        $financialInstitutionBanks = FinancialInstitution::onlyForCompany($company->id)->onlyBanks()->orderByBankName()->get();
        $accountTypes = AccountType::onlyCashAccounts()->get();
        return view('bank_statement_form', [
            'company' => $company,
            'financialInstitutionBanks' => $financialInstitutionBanks,
            'accountTypes'=>$accountTypes,
            'selectedAccountTypeName'=>$selectedAccountTypeName,
            'selectedCurrency'=>$selectedCurrency
        ]);
    }

    public function result(Company $company, Request $request)
    {
        $built = $this->buildStatementRows($company, $request);

        if ($built === null) {
            return redirect()->back()->with('fail', __('No Data Found'));
        }

        return view('bank_statement_result', array_merge($built['meta'], [
            'results' => $this->paginate($built['results'], 50),
        ]));
    }

    /**
     * * تصدير كل الصفوف — مش الصفحة المعروضة بس
     *
     * * أزرار التصدير الموجودة في الشاشة بتاعة DataTables ، و الجدول
     * * مقسّم صفحات من السيرفر (50 صف) ، فهي بتصدّر اللي على الشاشة بس.
     * * الزرار ده بيعيد نفس الاستعلام من غير تقسيم و بيطلّع الملف كامل
     */
    public function exportAll(Company $company, Request $request)
    {
        $built = $this->buildStatementRows($company, $request);

        if ($built === null) {
            return redirect()->back()->with('fail', __('No Data Found'));
        }

        $meta = $built['meta'];
        $headings = $this->exportHeadings($meta);
        $rows = $this->exportRows($built['results'], $meta);

        $fileName = implode(' - ', array_filter([
            __('Bank Statement'),
            $meta['financialInstitutionName'],
            $meta['accountNumber'],
            $meta['currency'],
        ])).'.xlsx';

        return (new BankStatementExport($headings, $rows))->download($fileName);
    }

    /**
     * * بناء صفوف الكشف من غير أي تقسيم صفحات
     *
     * * العرض و التصدير الاتنين بيستخدموها ، فمستحيل يختلفوا في الترشيح
     * * أو الترتيب
     *
     * @return array{results: \Illuminate\Support\Collection, meta: array<string, mixed>}|null
     */
    private function buildStatementRows(Company $company, Request $request): ?array
    {
        $startDate = $request->get('start_date');
        $endDate = $request->get('end_date');
        $financialInstitutionId = $request->get('financial_institution_id');
        $financialInstitution = FinancialInstitution::find($financialInstitutionId);
        $financialInstitutionName = $financialInstitution->getName();
        $accountTypeId = $request->get('account_type');
        $accountNumber = $request->get('account_number');
        $currencyName = $request->get('currency');
        $results = [];
        $accountType = AccountType::find($accountTypeId);
        
        /**
         * @var AccountType $accountType
         */
    
        $accountTypeName = $accountType->getName() ;
        $isCurrentAccount = $accountType->isCurrentAccount() ;
        $statementModelName = null;
        if ($isCurrentAccount) {
            $statementModelName = 'CurrentAccountBankStatement';
            $financialInstitutionAccount = FinancialInstitutionAccount::findByAccountNumber($accountNumber, $company->id, $financialInstitutionId);
            $results = DB::table('current_account_bank_statements')
            ->where('date', '>=', $startDate)
            ->where('date', '<=', $endDate)
            /**
             * * is_active =1
             * * علشان الكوميشن ما تجيش في حاله ال
             * * lg issuance
             */
            ->where('current_account_bank_statements.is_active', 1)
            ->where('current_account_bank_statements.financial_institution_account_id', $financialInstitutionAccount->id)
            ->where('current_account_bank_statements.company_id', $company->id)
            ->join('financial_institution_accounts', 'financial_institution_account_id', '=', 'financial_institution_accounts.id')
            ->where('financial_institution_accounts.currency', $currencyName)
            ->where('current_account_bank_statements.date', '>=', $startDate)
            ->where('current_account_bank_statements.date', '<=', $endDate)
            ->leftJoin('money_received', 'current_account_bank_statements.money_received_id', '=', 'money_received.id')
            ->selectRaw('current_account_bank_statements.*,financial_institution_accounts.*,money_received.is_reviewed,money_received.reviewed_by,current_account_bank_statements.id as id,current_account_bank_statements.full_date as full_date,current_account_bank_statements.date as date')
            ->orderByRaw('current_account_bank_statements.full_date desc , current_account_bank_statements.id desc')
            ->get();
            
            
        } elseif ($accountType->isCleanOverdraftAccount()) {
            $statementModelName = 'CleanOverdraftBankStatement';
            $cleanOverdraft  = CleanOverdraft::findByAccountNumber($accountNumber, $company->id, $financialInstitutionId);
            
            $results = DB::table('clean_overdraft_bank_statements')
                 ->where('clean_overdraft_bank_statements.company_id', $company->id)
                 ->where('date', '>=', $startDate)
                 ->where('date', '<=', $endDate)
                 ->where('clean_overdraft_id', $cleanOverdraft->id)
                 ->join('clean_overdrafts', 'clean_overdraft_bank_statements.clean_overdraft_id', '=', 'clean_overdrafts.id')
                 ->where('clean_overdrafts.currency', '=', $currencyName)
                //  ->leftJoin('money_received','current_account_bank_statements.money_received_id','=','money_received.id')
                ->orderByRaw('clean_overdraft_bank_statements.full_date desc , clean_overdraft_bank_statements.id desc')
                ->selectRaw('*,clean_overdraft_bank_statements.id as id')
                 ->get();
            
        } elseif ($accountType->isFullySecuredOverdraftAccount()) {
            $fullySecuredOverdraft  = FullySecuredOverdraft::findByAccountNumber($accountNumber, $company->id, $financialInstitutionId);
            $statementModelName = 'FullySecuredOverdraftBankStatement';
            $results = DB::table('fully_secured_overdraft_bank_statements')
                 ->where('fully_secured_overdraft_bank_statements.company_id', $company->id)
                 ->where('date', '>=', $startDate)
                 ->where('date', '<=', $endDate)
                 ->where('fully_secured_overdraft_id', $fullySecuredOverdraft->id)
                 ->join('fully_secured_overdrafts', 'fully_secured_overdraft_bank_statements.fully_secured_overdraft_id', '=', 'fully_secured_overdrafts.id')
                 ->where('fully_secured_overdrafts.currency', '=', $currencyName)
                 ->selectRaw('*,fully_secured_overdraft_bank_statements.id as id')
                 ->orderByRaw('fully_secured_overdraft_bank_statements.full_date desc, fully_secured_overdraft_bank_statements.id desc')
                 ->get();
        } elseif ($accountType->isOverdraftAgainstCommercialPaperAccount()) {
            $statementModelName = 'OverdraftAgainstCommercialPaperBankStatement';
            
            $overdraftAgainstCommercialPaper  = OverdraftAgainstCommercialPaper::findByAccountNumber($accountNumber, $company->id, $financialInstitutionId);
            $results = DB::table('overdraft_against_commercial_paper_bank_statements')
                 ->where('overdraft_against_commercial_paper_bank_statements.company_id', $company->id)
                 ->where('date', '>=', $startDate)
                 ->where('date', '<=', $endDate)
                 ->where('overdraft_against_commercial_paper_id', $overdraftAgainstCommercialPaper->id)
                 ->join('overdraft_against_commercial_papers', 'overdraft_against_commercial_paper_bank_statements.overdraft_against_commercial_paper_id', '=', 'overdraft_against_commercial_papers.id')
                 ->where('overdraft_against_commercial_papers.currency', '=', $currencyName)
                 ->orderByRaw('overdraft_against_commercial_paper_bank_statements.full_date desc, overdraft_against_commercial_paper_bank_statements.id desc')
                 ->selectRaw('* , overdraft_against_commercial_paper_bank_statements.limit as statement_limit,overdraft_against_commercial_paper_bank_statements.id as id')
                 ->get();
        } elseif ($accountType->isOverdraftAgainstAssignmentOfContractAccount()) {
            $statementModelName = 'OverdraftAgainstAssignmentOfContractBankStatement';
            $overdraftAgainstAgainstAssignmentOfContract  = OverdraftAgainstAssignmentOfContract::findByAccountNumber($accountNumber, $company->id, $financialInstitutionId);
            $odaId = $overdraftAgainstAgainstAssignmentOfContract ? $overdraftAgainstAgainstAssignmentOfContract->id:0;
            $results = DB::table('overdraft_against_assignment_of_contract_bank_statements')
                 ->where('overdraft_against_assignment_of_contract_bank_statements.company_id', $company->id)
                 ->where('date', '>=', $startDate)
                 ->where('date', '<=', $endDate)
                 ->where('overdraft_against_assignment_of_contract_id', $odaId)
                 ->join('overdraft_against_assignment_of_contracts', 'overdraft_against_assignment_of_contract_bank_statements.overdraft_against_assignment_of_contract_id', '=', 'overdraft_against_assignment_of_contracts.id')
                 ->where('overdraft_against_assignment_of_contracts.currency', '=', $currencyName)
                 ->orderByRaw('overdraft_against_assignment_of_contract_bank_statements.full_date desc, overdraft_against_assignment_of_contract_bank_statements.id desc')
                 ->selectRaw('* , overdraft_against_assignment_of_contract_bank_statements.limit as statement_limit,overdraft_against_assignment_of_contract_bank_statements.id as id')
                 ->get();
        }
        if (!count($results)) {
            return null;
        }

        return [
            'results' => collect($results),
            'meta' => [
                'currency' => $currencyName,
                'isCurrentAccount'=>$isCurrentAccount,
                'financialInstitutionName'=>$financialInstitutionName,
                'accountTypeName'=>$accountTypeName,
                'accountNumber'=>$accountNumber,
                'isAgainstCommercialPaper'=>$accountType->isOverdraftAgainstCommercialPaperAccount(),
                'isAgainstAssignmentOfContract'=>$accountType->isOverdraftAgainstAssignmentOfContractAccount(),
                'statementModelName'=>$statementModelName
            ],
        ];
    }
    
    /**
     * * نفس أعمدة الشاشة بالترتيب — من غير عمود الإجراءات (مالوش معنى في
     * * ملف) و من غير الترقيم التسلسلي (اكسل بيرقّم لوحده)
     *
     * @param  array<string, mixed>  $meta
     * @return array<int, string>
     */
    private function exportHeadings(array $meta): array
    {
        $headings = [__('Date')];

        if (! $meta['isCurrentAccount']) {
            $headings[] = __('Limit');

            if ($meta['isAgainstCommercialPaper'] || $meta['isAgainstAssignmentOfContract']) {
                $headings[] = __('Actual Limit');
            }
        }

        $headings[] = __('Beginning Balance');
        $headings[] = __('Debit');
        $headings[] = __('Credit');
        $headings[] = __('End Balance');

        if (! $meta['isCurrentAccount']) {
            $headings[] = __('Room');
            $headings[] = __('Calculated Interest');
        }

        $headings[] = __('Reviewed');
        $headings[] = __('Comment');

        return $headings;
    }

    /**
     * * بنبني القيم بنفس التعبيرات اللي في الشاشة بالظبط عشان الملف
     * * يطابق اللي المستخدم شايفه
     *
     * @param  array<string, mixed>  $meta
     * @return array<int, array<int, mixed>>
     */
    private function exportRows(Collection $results, array $meta): array
    {
        $lang = app()->getLocale();

        return $results->map(function ($row) use ($meta, $lang) {
            $cells = [Carbon::make($row->date)->format('d-m-Y')];

            if (! $meta['isCurrentAccount']) {
                $cells[] = (float) ($row->limit ?? 0);

                if ($meta['isAgainstCommercialPaper'] || $meta['isAgainstAssignmentOfContract']) {
                    $cells[] = (float) ($row->statement_limit ?? 0);
                }
            }

            $cells[] = (float) ($row->beginning_balance ?? 0);
            $cells[] = (float) ($row->debit ?? 0);
            $cells[] = (float) ($row->credit ?? 0);
            $cells[] = (float) ($row->end_balance ?? 0);

            if (! $meta['isCurrentAccount']) {
                $cells[] = (float) ($row->room ?? 0);
                $cells[] = (float) ($row->interest_amount ?? 0);
            }

            $cells[] = getReviewedText(getBankStatementReviewed($row));
            $cells[] = ($row->{'comment_'.$lang} ?? null) ?: getBankStatementComment($row);

            return $cells;
        })->all();
    }

    public function paginate(\Illuminate\Support\Collection $results, $pageSize)
    {
        $page = Paginator::resolveCurrentPage('page');
    
        $total = $results->count();
        return $this->paginator($results->forPage($page, $pageSize), $total, $pageSize, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]);

    }

    public function paginator($items, $total, $perPage, $currentPage, $options)
    {
        return Container::getInstance()->makeWith(LengthAwarePaginator::class, compact(
            'items',
            'total',
            'perPage',
            'currentPage',
            'options'
        ));
    }
    public function updateCommissionFees(Company $company, Request $request)
    {
        $credit = (float) number_unformat($request->get('credit'));
        $date = Carbon::make($request->get('date'))->format('Y-m-d');
        /**
         * * صفوف العمولة موجودة في كشف الحساب الجاري بس ، ولازم تبقى تبع نفس
         * * الشركة اللي في الرابط. قبل كده اسم الـ model والـ id كانوا
         * * بيتاخدوا من الـ request زي ما هم ، فأي صف لأي شركة كان بيتعدل
         */
        $bankStatementRecord = $request->get('statement_model_name') === 'CurrentAccountBankStatement'
            ? CurrentAccountBankStatement::where('company_id', $company->id)->where('is_commission_fees', 1)->find((int) $request->get('statement_id'))
            : null;
        if (! $bankStatementRecord) {
            return redirect()->back()->with('fail', __('No Data Found'));
        }
        /**
         * * عمولة الاعتماد (LC) بتتسجل في نفس الكشف ومالهاش خطاب ضمان ،
         * * وكانت بتقع بـ 500
         */
        $letterOfGuaranteeIssuance = LetterOfGuaranteeIssuance::find($bankStatementRecord->letter_of_guarantee_issuance_id);
        if (! $letterOfGuaranteeIssuance) {
            return redirect()->back()->with('fail', __('This commission is not linked to a letter of guarantee, so it can not be edited here'));
        }
        /**
         * * المستخدم اللي مالوش بيانات أودو في شركة مربوطة بأودو بيتمنع قبل
         * * ما يوصل هنا (middleware lgOdooUser على الـ route)
         *
         * * تابين على نفس الصف في نفس اللحظة كانوا بيعملوا قيدين في أودو.
         * * الصف بيتقري تاني بعد القفل عشان رقم القيد يبقى آخر واحد. 5 دقايق
         * * عشان أودو البطيء مايخلّيش القفل يخلص والطلب لسه شغال
         */
        $lock = Cache::lock('lg-commission-fees-row-'.$bankStatementRecord->id, 300);
        if (! $lock->get()) {
            return redirect()->back()->with('fail', __('This commission is being changed right now. Please try again in a moment'));
        }
        try {
            $bankStatementRecord->refresh();
            /**
             * * المستخدمين بيدوسوا Confirm على أول ربع بعد الإصدار على طول بنفس
             * * المبلغ والتاريخ ، وده اللي عمل الـ 5 قيود المكررة. لو مفيش حاجة
             * * اتغيرت والصف عليه قيد ، مفيش حاجة تتبعت لأودو خالص
             */
            if ($bankStatementRecord->lg_commission_fees_journal_entry_id
                && abs((float) $bankStatementRecord->credit - $credit) < 0.005
                && Carbon::make($bankStatementRecord->date)->format('Y-m-d') === $date) {
                return redirect()->back()->with('success', __('Data Updated Successfully'));
            }
            /**
             * * أودو الأول ، وبعدين الحفظ عندنا. لو أودو فشل مفيش حاجة بتتغير
             * * في الكشف
             *
             * * ربع قبل بداية الربط ومالوش قيد : يتحفظ عندنا بس ، زي الإصدار
             * * والتجديد والإلغاء
             */
            $sendsToOdoo = $company->hasOdooIntegrationCredentials()
                && ($bankStatementRecord->lg_commission_fees_journal_entry_id || $company->withinIntegrationDate($date));
            if ($sendsToOdoo) {
                try {
                    $this->replaceCommissionFeesInOdoo($company, $bankStatementRecord, $letterOfGuaranteeIssuance, $credit, $date);
                } catch (\Throwable $e) {
                    report($e);

                    return redirect()->back()->with('fail', __('Odoo did not accept the commission change, so the amount and date were not changed. Please try again'));
                }
            }
            $bankStatementRecord->handleFullDateAfterDateEdit($date, 0, $credit);
        } finally {
            $lock->release();
        }

        return redirect()->back()->with('success', __('Data Updated Successfully'));
    }

    /**
     * * بيعمل قيد الصف الجديد في أودو ، وبعدين بيمسح القديم
     *
     * * الجديد الأول : لو أودو رفضه (فترة مقفولة مثلًا) القديم بيفضل زي ما
     * * هو. ولو مسح القديم فشل ، الجديد بيتمسح ، فالنتيجة كأن مفيش حاجة حصلت.
     * * قبل كده القديم كان بيتمسح الأول ، فلو الجديد فشل الربع كان بيضيع
     * * من أودو
     *
     * * أول فترة في الخطاب الجديد قيدها متسجل على الخطاب وعلى الصف بنفس
     * * الرقم ، فلما يتمسح بيتفضّى من الخطاب كمان ، عشان حذف الخطاب بعدين
     * * مايحاولش يمسح قيد مش موجود
     *
     * * أرقام القيود بتتكتب بـ DB::table عشان مالهاش علاقة بالرصيد
     */
    private function replaceCommissionFeesInOdoo(Company $company, CurrentAccountBankStatement $bankStatementRecord, LetterOfGuaranteeIssuance $letterOfGuaranteeIssuance, float $credit, string $date): void
    {
        /**
         * * كل بيانات القيد الجديد الأول ، وأي حاجة ناقصة توقفنا قبل أي
         * * عملية في أودو
         */
        $financialInstitutionAccountForCommissionAndFees = FinancialInstitutionAccount::find($letterOfGuaranteeIssuance->getCommissionFeesAccountId());
        $ref = $letterOfGuaranteeIssuance->getLgTypeFormatted() . ' Commission Fees';
        $debitOdooAccountId = $company->odooSetting->getLetterOfGuaranteeCommissionFeesId();
        $fromAccountNumber = $financialInstitutionAccountForCommissionAndFees->getAccountNumber();
        $journalId = $financialInstitutionAccountForCommissionAndFees->financialInstitution->getJournalIdForAccount(27, $fromAccountNumber);
        $accountOdooId = $financialInstitutionAccountForCommissionAndFees->financialInstitution->getOdooIdForAccount(27, $fromAccountNumber);
        $odooCurrencyId = Currency::getOdooId($letterOfGuaranteeIssuance->getLgCurrency());
        $partnerOdooId = $letterOfGuaranteeIssuance->getBeneficiaryOdooId();
        if (! $journalId || ! $accountOdooId || ! $partnerOdooId) {
            throw new \RuntimeException('LG #'.$letterOfGuaranteeIssuance->id.' commission can not go to Odoo: the bank journal, the bank account or the beneficiary is not linked to Odoo');
        }
        $analytic_distribution = $letterOfGuaranteeIssuance->formatAnalysisDistribution();
        $amountInMainFunctionalCurrency = $letterOfGuaranteeIssuance->getAmountInMainFunctionalCurrency($credit, $date);

        $odooLetterOfGuaranteeIssuanceService = app(LetterOfGuaranteeService::class, ['company' => $company]);
        $result = $odooLetterOfGuaranteeIssuanceService->createLgIssuanceCashCover($date, $credit, $journalId, $odooCurrencyId, $debitOdooAccountId, $accountOdooId, $partnerOdooId, $ref, $ref, $analytic_distribution, $amountInMainFunctionalCurrency);

        $currentJournalEntryId = (int) $bankStatementRecord->lg_commission_fees_journal_entry_id;
        if ($currentJournalEntryId) {
            try {
                $odooLetterOfGuaranteeIssuanceService->unlink($currentJournalEntryId);
            } catch (\Throwable $e) {
                $this->removeNewCommissionEntryAfterFailedReplace($odooLetterOfGuaranteeIssuanceService, (int) $result['journal_entry_id'], $currentJournalEntryId, $bankStatementRecord->id);

                throw $e;
            }
            if ((int) $letterOfGuaranteeIssuance->commission_fees_journal_entry_id === $currentJournalEntryId) {
                DB::table('letter_of_guarantee_issuances')->where('id', $letterOfGuaranteeIssuance->id)->update([
                    'commission_fees_journal_entry_id' => null,
                    'odoo_commission_fees_reference' => null,
                ]);
            }
        }

        DB::table('current_account_bank_statements')->where('id', $bankStatementRecord->id)->update([
            'lg_commission_fees_journal_entry_id' => $result['journal_entry_id'],
            'odoo_lg_commission_fees_reference' => $result['reference'],
        ]);
    }

    /**
     * * القديم مااتمسحش ، فبنمسح الجديد عشان مايبقاش فيه قيدين لنفس الربع.
     * * لو ده كمان فشل ، الجديد بيفضل في أودو والصف على القديم ، فبنسجل
     * * الرقمين في الـ log عشان المحاسب يقدر يلاقيه
     */
    private function removeNewCommissionEntryAfterFailedReplace(LetterOfGuaranteeService $odooLetterOfGuaranteeIssuanceService, int $newJournalEntryId, int $oldJournalEntryId, int $bankStatementRecordId): void
    {
        try {
            $odooLetterOfGuaranteeIssuanceService->unlink($newJournalEntryId);
        } catch (\Throwable $rollbackFailure) {
            Log::error('LG commission: a new Odoo entry was left behind after a failed replace', [
                'current_account_bank_statement_id' => $bankStatementRecordId,
                'new_journal_entry_id' => $newJournalEntryId,
                'old_journal_entry_id' => $oldJournalEntryId,
                'error' => $rollbackFailure->getMessage(),
            ]);
        }
    }
    public function updateBankStatementRow(Company $company, Request $request)
    {

        $statementModelName = $request->get('statement_model_name');
        $statementId = $request->get('statement_id');
        $credit = number_unformat($request->get('credit', 0));
        $debit = number_unformat($request->get('debit', 0));
        $date = Carbon::make($request->get('date'))->format('Y-m-d');
        $fullModelClass = 'App\Models\\'.$statementModelName;
        $bankStatementRecord = $fullModelClass::find($statementId) ;
		if(!$bankStatementRecord){
			return redirect()->back()->with('fail', __('No Data Found'));
		}
		/**
		 * * صف فايدة آخر الشهر هو فايدة شهره: التريجر بيجمع فايدة الشهر كله عليه ، و
		 * * المولّد بيعمل صف واحد لكل شهر بتاريخ آخر الشهر. لو اتنقل لشهر تاني ، شهره
		 * * بيفضل من غير فايدة والشهر التاني بيتحسب مرتين ، وأول حفظ للتسهيل بيعمل
		 * * صف جديد مكانه. عشان كده تاريخه يتغير جوه شهره بس. ده للخمس أنواع overdraft بس:
		 * * الحساب الجاري ممكن ينتقل لشهر تاني (شركة 92 بتسجل الفايدة بتاريخ البنك ، أول الشهر اللي بعده)
		 */
		if (in_array($bankStatementRecord->getTable(), \App\Support\BankStatements\OverdraftStatementCascade::TABLES, true)
			&& in_array($bankStatementRecord->interest_type ?? null, ['end_of_month', 'end_of_month_final'], true)
			&& Carbon::make($bankStatementRecord->date)->format('Y-m') !== Carbon::make($date)->format('Y-m')) {
			return redirect()->back()->with('fail', __('The interest date must stay within :month.', ['month' => Carbon::make($bankStatementRecord->date)->format('m-Y')]));
		}
		/**
		 * * كشف الحساب الجاري هو الوحيد اللي عنده financial_institution_account_id ،
		 * * أما كشوف الأوفردرافت فمالهاش العمود ده ولا ليها حساب في
		 * * financial_institution_accounts أصلاً — فمفيش حساب نبني عليه قيد أودو.
		 * * قبل كده الكود كان بيفترض إن الحساب موجود دايماً وبيقع بـ 500 على أي
		 * * صف أوفردرافت ، وبكده تعديل الصف نفسه كان مستحيل
		 */
		$financialInstitutionAccountId = $bankStatementRecord->financial_institution_account_id ?? null;
		$financialInstitutionAccount = $financialInstitutionAccountId ? FinancialInstitutionAccount::find($financialInstitutionAccountId) : null;
		$financialInstitutionId = $financialInstitutionAccount?->financialInstitution?->id;
		/**
		 * * الحفظ بيعمل قيد فايدة في أودو بالمبلغ الجديد (حتى لو صفر). لو البنك
		 * * مش مربوط بحساب إيراد فوائد أو الحساب مالوش Odoo Code ، بنرفض قبل ما
		 * * نفك القيد القديم أو نعدّل الصف ، بدل ما نقع بـ 500 في النص
		 */
		if($financialInstitutionAccount && $financialInstitutionId
			&& $error = (new TimeOfDeposit())->interestOdooLinkError($date,$financialInstitutionId,$financialInstitutionAccountId,$company)){
			return redirect()->back()->with('fail',$error);
		}
		/**
		 * * الشركة من غير تكامل أودو ما عندهاش odoo_db_url ، و
		 * * AuthTrait::$url نوعه string مش nullable — فمجرد إنشاء
		 * * السيرفس كان بيرمي TypeError و يمنع تعديل صف الكشف من
		 * * أصله . نفس الحارس اللي باقي مسارات أودو بتستخدمه ، و هو
		 * * بيغطي الحالتين اللي بتوقّع الـ constructor : بيانات الشركة
		 * * الناقصة و المستخدم اللي ماعندوش يوزر/باسورد أودو
		 */
		if($bankStatementRecord->interest_journal_entry_id && $company->hasOdooIntegrationCredentials()){
			(new CashExpenseOdooService($company))->unlink($bankStatementRecord->interest_journal_entry_id);
		}elseif($bankStatementRecord->interest_journal_entry_id){
			Log::info('Bank statement row updated without unlinking its Odoo interest entry: no Odoo integration credentials', [
				'company_id' => $company->id,
				'statement_model_name' => $statementModelName,
				'statement_id' => $statementId,
				'interest_journal_entry_id' => $bankStatementRecord->interest_journal_entry_id,
			]);
		}
		if($financialInstitutionAccount && $financialInstitutionId){
			(new TimeOfDeposit())->storePeriodInterestOdooRelations($bankStatementRecord,$date,$debit,$financialInstitutionId , $financialInstitutionAccountId,$company);
		}else{
			Log::info('Bank statement row updated without an Odoo interest entry: no financial institution account on the row', [
				'company_id' => $company->id,
				'statement_model_name' => $statementModelName,
				'statement_id' => $statementId,
				'financial_institution_account_id' => $financialInstitutionAccountId,
			]);
		}
        $bankStatementRecord->handleFullDateAfterDateEdit($date, $debit, $credit);
        return redirect()->back()->with('success', __('Data Updated Successfully'));
    }
}
