<?php

namespace Tests\Feature\BankStatements;

use App\Models\Company;
use App\Models\FinancialInstitution;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * فايدة آخر الشهر في كشوف الأوفردرافت ، على الـ triggers الحقيقية.
 *
 * قرار 2026-12-06: كل أنواع الأوفردرافت على 360 يوم. بسعر 36% في السنة ، مديونية
 * 100,000 عليها 100 في اليوم (محسوبة باليد).
 *
 * اللي كان بيحصل قبل كده:
 *   - fully secured و commercial paper و assignment of contract: الفايدة بالسالب ، فصف
 *     آخر الشهر كان بيقلل المديونية ، وأيام الصف نفسه كانت بتضيع (شهر من غير حركات = صفر)
 *   - الـ LC overdraft والتلاتة دول كانوا على 365
 *   - الـ modal بيبعت is_end_of_month_final ، والـ enum مكانش فيه القيمة دي ، فالنوع
 *     بيتخزن '' والقلم بيختفي
 *   - تاريخ صف الفايدة كان ممكن يتنقل لشهر تاني
 *
 * بيشتغل على SMOKE_DB (قاعدة فيها الـ schema والـ triggers بتاعة المشروع ده) ، وكل حاجة
 * بتترجع بالـ DatabaseTransactions. التواريخ في 1999 عشان ماتلمسش داتا حقيقية.
 */
class OverdraftMonthEndInterestTest extends TestCase
{
    use DatabaseTransactions;

    /** facility table => [statements table, foreign key, rates table, statement model] */
    private const OVERDRAFTS = [
        'clean_overdrafts' => ['clean_overdraft_bank_statements', 'clean_overdraft_id', 'clean_overdraft_rates', 'CleanOverdraftBankStatement'],
        'fully_secured_overdrafts' => ['fully_secured_overdraft_bank_statements', 'fully_secured_overdraft_id', 'fully_secured_overdraft_rates', 'FullySecuredOverdraftBankStatement'],
        'overdraft_against_commercial_papers' => ['overdraft_against_commercial_paper_bank_statements', 'overdraft_against_commercial_paper_id', 'overdraft_against_commercial_paper_rates', 'OverdraftAgainstCommercialPaperBankStatement'],
        'overdraft_against_assignment_of_contracts' => ['overdraft_against_assignment_of_contract_bank_statements', 'overdraft_against_assignment_of_contract_id', 'overdraft_against_assignment_of_contract_rates', 'OverdraftAgainstAssignmentOfContractBankStatement'],
    ];

    private const FACILITY_MODELS = [
        'clean_overdrafts' => 'CleanOverdraft',
        'fully_secured_overdrafts' => 'FullySecuredOverdraft',
        'overdraft_against_commercial_papers' => 'OverdraftAgainstCommercialPaper',
        'overdraft_against_assignment_of_contracts' => 'OverdraftAgainstAssignmentOfContract',
    ];

    private Company $company;

    private int $bankId;

    public function createApplication()
    {
        putenv('ROUTING_LOCALE=en');
        $_ENV['ROUTING_LOCALE'] = 'en';
        $_SERVER['ROUTING_LOCALE'] = 'en';

        return parent::createApplication();
    }

    protected function tearDown(): void
    {
        putenv('ROUTING_LOCALE');
        unset($_ENV['ROUTING_LOCALE'], $_SERVER['ROUTING_LOCALE']);

        parent::tearDown();
    }

    protected function setUpTraits()
    {
        config(['database.connections.mysql.database' => env('SMOKE_DB', 'veroanalysisb_dev')]);
        DB::purge('mysql');

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);

        try {
            DB::table('companies')->limit(1)->get();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Development database not reachable: '.$e->getMessage());
        }

        $companyIds = DB::table('company_systems')->where('system_name', CASH_VERO)->pluck('company_id');
        $bank = FinancialInstitution::query()->whereIn('company_id', $companyIds)->first();
        if (! $bank) {
            $this->markTestSkipped('Development database has no cash-management company with a financial institution.');
        }
        $this->company = Company::findOrFail($bank->company_id);
        $this->bankId = $bank->id;
    }

    public static function overdraftProvider(): array
    {
        return array_combine(array_keys(self::OVERDRAFTS), array_map(fn ($table) => [$table], array_keys(self::OVERDRAFTS)));
    }

    /** 1 يناير سحب 100,000 ، 21 يناير 10,000: 20 يوم × 100 + 10 أيام × 110 = 3,100 والمديونية 113,100 */
    #[DataProvider('overdraftProvider')]
    public function test_the_month_end_row_charges_the_whole_month_as_debt(string $facilityTable): void
    {
        $facilityId = $this->makeOverdraft($facilityTable);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $this->movement($facilityTable, $facilityId, '1999-01-21', 10000);
        $interestRow = $this->monthEndRow($facilityTable, $facilityId, '1999-01-31');
        $this->settle($facilityTable, $facilityId);

        $row = $this->row($facilityTable, $interestRow);
        $this->assertEqualsWithDelta(3100, (float) $row->credit, 0.01);
        $this->assertEqualsWithDelta(-113100, (float) $row->end_balance, 0.01);
    }

    /** شهر مفيهوش غير صف الفايدة: يناير 30 يوم × 100 = 3,000 ، فبراير 28 يوم × 103 = 2,884 */
    #[DataProvider('overdraftProvider')]
    public function test_a_month_with_no_other_movement_still_charges_its_days(string $facilityTable): void
    {
        $facilityId = $this->makeOverdraft($facilityTable);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $january = $this->monthEndRow($facilityTable, $facilityId, '1999-01-31');
        $february = $this->monthEndRow($facilityTable, $facilityId, '1999-02-28');
        $this->settle($facilityTable, $facilityId);

        $this->assertEqualsWithDelta(3000, (float) $this->row($facilityTable, $january)->credit, 0.01);
        $this->assertEqualsWithDelta(2884, (float) $this->row($facilityTable, $february)->credit, 0.01);
    }

    /** الرقم اللي المحاسب كتبه بالقلم بيفضل ، والنوع بيتخزن end_of_month_final مش '' */
    #[DataProvider('overdraftProvider')]
    public function test_a_figure_typed_with_the_pencil_stays(string $facilityTable): void
    {
        $facilityId = $this->makeOverdraft($facilityTable);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $interestRow = $this->monthEndRow($facilityTable, $facilityId, '1999-01-31');
        $this->settle($facilityTable, $facilityId);

        $this->editInterestRow($facilityTable, $interestRow, '1999-01-31', 2500)->assertSessionHasNoErrors();
        $this->movement($facilityTable, $facilityId, '1999-01-15', 1000);
        $this->settle($facilityTable, $facilityId);

        $row = $this->row($facilityTable, $interestRow);
        $this->assertSame('end_of_month_final', $row->interest_type);
        $this->assertEqualsWithDelta(2500, (float) $row->credit, 0.01);
    }

    #[DataProvider('overdraftProvider')]
    public function test_the_interest_date_cannot_move_to_another_month(string $facilityTable): void
    {
        $facilityId = $this->makeOverdraft($facilityTable);
        $interestRow = $this->monthEndRow($facilityTable, $facilityId, '1999-01-31');

        $this->editInterestRow($facilityTable, $interestRow, '1999-02-05', 2500)->assertSessionHas('fail');
        $this->assertSame('1999-01-31', $this->row($facilityTable, $interestRow)->date);

        $this->editInterestRow($facilityTable, $interestRow, '1999-01-28', 2500)->assertSessionMissing('fail');
        $this->assertSame('1999-01-28', $this->row($facilityTable, $interestRow)->date);
    }

    public function test_the_lc_overdraft_charges_on_a_360_day_year(): void
    {
        $facilityId = DB::table('letter_of_credit_facilities')->insertGetId([
            'company_id' => $this->company->id,
            'financial_institution_id' => $this->bankId,
            'name' => 'LC-MEI-'.uniqid(),
            'currency' => 'EGP',
            'limit' => 1000000,
            'contract_start_date' => '1999-01-01',
            'contract_end_date' => '1999-12-31',
            'interest_rate' => 36,
        ]);
        $lcRow = fn (string $type, string $date, float $credit, string $interestType = 'normal') => DB::table('lc_overdraft_bank_statements')->insertGetId([
            'company_id' => $this->company->id,
            'lc_facility_id' => $facilityId,
            'lc_issuance_id' => 0,
            'source' => 'lc-facility',
            'type' => $type,
            'priority' => $type === 'interest' ? 1 : 3,
            'interest_type' => $interestType,
            'date' => $date,
            'full_date' => $date.($type === 'interest' ? ' 23:59:59' : ' 10:00:00'),
            'limit' => 1000000,
            'debit' => 0,
            'credit' => $credit,
        ]);
        $lcRow('credit', '1999-01-01', 100000);
        $lcRow('credit', '1999-01-21', 10000);
        $interestRow = $lcRow('interest', '1999-01-31', 0, 'end_of_month');
        foreach ([1, 2] as $pass) {
            DB::table('lc_overdraft_bank_statements')->where('lc_facility_id', $facilityId)
                ->orderBy('date')->orderBy('priority')->orderBy('id')->pluck('id')
                ->each(fn ($id) => DB::table('lc_overdraft_bank_statements')->where('id', $id)->update(['updated_at' => now()]));
        }

        $row = DB::table('lc_overdraft_bank_statements')->where('id', $interestRow)->first();
        $this->assertEqualsWithDelta(3100, (float) $row->credit, 0.01);
        $this->assertEqualsWithDelta(-113100, (float) $row->end_balance, 0.01);
    }

    /**
     * رصيد صف آخر الشهر لازم يشمل فايدة الصف نفسه. الـ trigger كان بيحسب الرصيد الأول وبعدين يحط
     * الـ credit ، فالرصيد (وكل رصيد بعده) كان بيفضل بالـ credit بتاع الحفظ اللي قبله.
     * سحب 25,000 يوم 21 يناير: يناير 20 × 100 + 10 × 125 = 3,250 (المديونية 128,250) ،
     * فبراير 28 × 128.25 = 3,591 (المديونية 131,841). أرقام صحيحة عشان الـ test ده عن الرصيد بس.
     */
    #[DataProvider('overdraftProvider')]
    public function test_a_drawing_added_before_the_month_end_moves_every_balance_after_it(string $facilityTable): void
    {
        [$statementsTable, $foreignKey, , $statementModel] = self::OVERDRAFTS[$facilityTable];
        $facilityId = $this->makeOverdraft($facilityTable);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $january = $this->monthEndRow($facilityTable, $facilityId, '1999-01-31');
        $february = $this->monthEndRow($facilityTable, $facilityId, '1999-02-28');
        $this->settle($facilityTable, $facilityId);
        $this->assertEqualsWithDelta(-105884, (float) $this->row($facilityTable, $february)->end_balance, 0.01);

        // زي ما التطبيق بيحفظ حركة جديدة: الـ created event بيحفظ كل الصفوف اللي بعدها مرة واحدة
        ('App\\Models\\'.$statementModel)::create([
            'company_id' => $this->company->id,
            $foreignKey => $facilityId,
            'money_received_id' => 0,
            'type' => 'payment',
            'date' => '1999-01-21',
            'limit' => 1000000,
            'debit' => 0,
            'credit' => 25000,
        ]);

        $this->assertEqualsWithDelta(3250, (float) $this->row($facilityTable, $january)->credit, 0.01);
        $this->assertEqualsWithDelta(-128250, (float) $this->row($facilityTable, $january)->end_balance, 0.01);
        $this->assertEqualsWithDelta(3591, (float) $this->row($facilityTable, $february)->credit, 0.01);
        $this->assertEqualsWithDelta(-131841, (float) $this->row($facilityTable, $february)->end_balance, 0.01);
        $previousEnd = null;
        foreach (DB::table($statementsTable)->where($foreignKey, $facilityId)->orderBy('date')->orderBy('priority')->orderBy('id')->get() as $row) {
            $this->assertEqualsWithDelta((float) $row->beginning_balance + (float) $row->debit - (float) $row->credit, (float) $row->end_balance, 0.01, "row {$row->id}");
            if ($previousEnd !== null) {
                $this->assertEqualsWithDelta($previousEnd, (float) $row->beginning_balance, 0.01, "row {$row->id} starts where the row before ended");
            }
            $previousEnd = (float) $row->end_balance;
        }
    }

    /**
     * الفايدة بتتحفظ بالقروش. MySQL بيثبت نوع @interestAmount من أول مرة الـ trigger يشتغل في الـ
     * connection ، ولو أول صف مالوش صف قبله كان بيفضل 0 (رقم صحيح) ، فكل الصفوف بعده بتتقرب لأقرب جنيه.
     * سحب 10,000 يوم 21 يناير: فبراير 28 × 113.1 = 3,166.80.
     */
    #[DataProvider('overdraftProvider')]
    public function test_the_interest_keeps_its_piastres(string $facilityTable): void
    {
        $facilityId = $this->makeOverdraft($facilityTable);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $this->movement($facilityTable, $facilityId, '1999-01-21', 10000);
        $this->monthEndRow($facilityTable, $facilityId, '1999-01-31');
        $february = $this->monthEndRow($facilityTable, $facilityId, '1999-02-28');
        $this->settle($facilityTable, $facilityId);

        $this->assertEqualsWithDelta(3166.80, (float) $this->row($facilityTable, $february)->credit, 0.001);
        $this->assertEqualsWithDelta(-116266.80, (float) $this->row($facilityTable, $february)->end_balance, 0.001);
    }

    /**
     * السعر اللي فيه كسر بيتحسب زي ما هو مكتوب. الـ trigger كان بيقسم السعر على 100 في decimal(5,2) ،
     * فـ 22.50% كانت بتبقى 0.23. اتلاقت في نسخة داتا الـ prod بتاعة cashvero يوم 2026-12-06: شركة 148 ،
     * Clean Overdraft رقم 61 ، سعره 22.50% من 2026-10-01 ، وكل صفوفه اتحسبت على 23%.
     * 100,000 لمدة 30 يوم: 100,000 × 22.5% × 30 / 360 = 1,875 (على 23% كانت 1,916.67).
     */
    #[DataProvider('overdraftProvider')]
    public function test_a_rate_with_a_fraction_is_charged_as_written(string $facilityTable): void
    {
        $facilityId = $this->makeOverdraft($facilityTable, 22.5);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $january = $this->monthEndRow($facilityTable, $facilityId, '1999-01-31');
        $this->settle($facilityTable, $facilityId);

        $row = $this->row($facilityTable, $january);
        $this->assertEqualsWithDelta(0.225, (float) $row->interest_rate_annually, 0.000001);
        $this->assertEqualsWithDelta(1875, (float) $row->credit, 0.001);
    }

    /**
     * الفايدة بتتحسب لحد القرش. سعر اليوم كان بيتقص لـ 9 أرقام عشرية قبل ما يتضرب في الرصيد ، فكان
     * بيضيع قروش على الأرصدة الكبيرة (اتشافت في شركة 148 ، Clean Overdraft رقم 62).
     * 12,464,152.17 لمدة 30 يوم على 23%: 12,464,152.17 × 23% × 30 / 360 = 238,896.2499 ← 238,896.25
     */
    #[DataProvider('overdraftProvider')]
    public function test_the_interest_is_worked_out_to_the_piastre(string $facilityTable): void
    {
        $facilityId = $this->makeOverdraft($facilityTable, 23);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 12464152.17);
        $january = $this->monthEndRow($facilityTable, $facilityId, '1999-01-31');
        $this->settle($facilityTable, $facilityId);

        $this->assertEqualsWithDelta(238896.25, (float) $this->row($facilityTable, $january)->credit, 0.001);
    }

    /**
     * الصف الجديد بياخد id جديد ، مش id صف اتمسح قبله. الـ trigger بتاع before delete كان بيركن الـ id
     * في temp_deleted_statements والـ model بيديه لأول صف جديد لنفس الشركة. الـ triggers بترتب صفوف
     * اليوم بالـ id والصفحة بترتبها بالوقت ، فالصف الجديد كان بيتحسب قبل صفوف اتسجلت قبله في نفس اليوم.
     */
    #[DataProvider('overdraftProvider')]
    public function test_a_row_saved_after_a_delete_gets_a_new_id(string $facilityTable): void
    {
        [$statementsTable, $foreignKey, , $statementModel] = self::OVERDRAFTS[$facilityTable];
        $statementClass = 'App\\Models\\'.$statementModel;
        $facilityId = $this->makeOverdraft($facilityTable);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $deleted = $this->movement($facilityTable, $facilityId, '1999-01-05', 1000);
        $later = $this->movement($facilityTable, $facilityId, '1999-01-05', 2000);

        $statementClass::find($deleted)->delete();
        $new = $statementClass::create([
            'company_id' => $this->company->id,
            $foreignKey => $facilityId,
            'money_received_id' => 0,
            'type' => 'payment',
            'date' => '1999-01-05',
            'limit' => 1000000,
            'debit' => 0,
            'credit' => 3000,
        ]);

        $this->assertNotSame($deleted, $new->id);
        $this->assertGreaterThan($later, $new->id, 'الصف الجديد بييجي بعد الصفوف اللي اتسجلت في نفس اليوم');
        if (DB::getSchemaBuilder()->hasTable('temp_deleted_statements')) {
            $this->assertSame(0, DB::table('temp_deleted_statements')->where('company_id', $this->company->id)->where('table_name', $statementsTable)->count());
        }
    }

    /**
     * الشهر بيفضل فيه صف فايدة واحد لما التسهيل يتحفظ. الـ generator كان بيدور على صف end_of_month
     * في آخر يوم في الشهر بالظبط ، فلو الصف اتكتب بالقلم (end_of_month_final) أو اتنقل لـ 28 كان
     * بيعمل صف تاني ، والـ trigger بيحط فايدة الشهر كله على كل صف فيهم (الشهر بيتحسب مرتين).
     * اتشافت بالـ resync على نسخة الداتا: CP رقم 10 بتاع شركة 136 ، صفوف آخر الشهر من 12 لـ 13.
     */
    #[DataProvider('overdraftProvider')]
    public function test_saving_the_facility_keeps_one_interest_row_in_a_month(string $facilityTable): void
    {
        $facilityId = $this->makeOverdraft($facilityTable);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $january = $this->monthEndRow($facilityTable, $facilityId, '1999-01-31');
        $february = $this->monthEndRow($facilityTable, $facilityId, '1999-02-28');
        $this->settle($facilityTable, $facilityId);
        $this->editInterestRow($facilityTable, $january, '1999-01-31', 2500)->assertSessionHasNoErrors();
        [$statementsTable] = self::OVERDRAFTS[$facilityTable];
        DB::table($statementsTable)->where('id', $february)->update(['date' => '1999-02-26', 'full_date' => '1999-02-26 23:59:59']);

        $facility = ('App\\Models\\'.self::FACILITY_MODELS[$facilityTable])::findOrFail($facilityId);
        $facility->handleEndOfMonthInterestForContractStatements('1999-01-01', '1999-02-28', $this->company->id);

        $rows = DB::table($statementsTable)->where(self::OVERDRAFTS[$facilityTable][1], $facilityId)->where('type', 'interest')
            ->orderBy('date')->get(['id', 'date', 'interest_type']);
        $this->assertSame([$january, $february], $rows->pluck('id')->all(), 'one row in January and one in February');
        $this->assertSame('end_of_month_final', $rows[0]->interest_type);
    }

    /**
     * قرارك 2026-12-06: القلم بيثبّت الرقم بس لو المبلغ اتغير. نقل التاريخ بنفس الرقم اللي
     * ظاهر بيسيب الصف للـ trigger.
     */
    #[DataProvider('overdraftProvider')]
    public function test_moving_only_the_date_keeps_the_row_worked_out_by_the_trigger(string $facilityTable): void
    {
        $facilityId = $this->makeOverdraft($facilityTable);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $interestRow = $this->monthEndRow($facilityTable, $facilityId, '1999-01-31');
        $this->settle($facilityTable, $facilityId);
        $shown = (float) $this->row($facilityTable, $interestRow)->credit;

        $this->editInterestRow($facilityTable, $interestRow, '1999-01-28', $shown)->assertSessionMissing('fail');
        $this->assertSame('end_of_month', $this->row($facilityTable, $interestRow)->interest_type);

        // 1 يناير 100,000 ، والصف اتنقل لـ 28: 27 يوم × 100 = 2,700
        $this->chainSettle($facilityTable, $facilityId);
        $this->assertEqualsWithDelta(2700, (float) $this->row($facilityTable, $interestRow)->credit, 0.01);
    }

    #[DataProvider('overdraftProvider')]
    public function test_moving_only_the_date_of_a_typed_row_keeps_the_typed_figure(string $facilityTable): void
    {
        $facilityId = $this->makeOverdraft($facilityTable);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $interestRow = $this->monthEndRow($facilityTable, $facilityId, '1999-01-31');
        $this->settle($facilityTable, $facilityId);
        $this->editInterestRow($facilityTable, $interestRow, '1999-01-31', 2500);

        $this->editInterestRow($facilityTable, $interestRow, '1999-01-28', 2500)->assertSessionMissing('fail');

        $row = $this->row($facilityTable, $interestRow);
        $this->assertSame('end_of_month_final', $row->interest_type);
        $this->assertEqualsWithDelta(2500, (float) $row->credit, 0.01);
    }

    /** الـ checkbox متشال: الصف بيرجع للـ trigger مهما كان الرقم اللي اتكتب */
    #[DataProvider('overdraftProvider')]
    public function test_an_edit_without_the_final_flag_leaves_the_row_to_the_trigger(string $facilityTable): void
    {
        $facilityId = $this->makeOverdraft($facilityTable);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $interestRow = $this->monthEndRow($facilityTable, $facilityId, '1999-01-31');
        $this->settle($facilityTable, $facilityId);
        $this->editInterestRow($facilityTable, $interestRow, '1999-01-31', 2500);

        $this->editInterestRow($facilityTable, $interestRow, '1999-01-31', 2600, final: false)->assertSessionMissing('fail');

        $row = $this->row($facilityTable, $interestRow);
        $this->assertSame('end_of_month', $row->interest_type);
        $this->assertEqualsWithDelta(3000, (float) $row->credit, 0.01);
    }

    /**
     * صف آخر الشهر اللي اتحفظ بعد حركة في نفس اليوم بياخد رصيدها. الـ triggers بتربط صفوف
     * اليوم بالـ id ، والتطبيق كان بيحفظهم تاني بالـ priority الأول (صف آخر الشهر 1 والحركة 3).
     * 100,000 يوم 1-1 ، 25,000 يوم 1-10 ، 10,000 يوم 1-31 متحفظة قبل صف آخر الشهر:
     * يناير 9 × 100 + 21 × 125 = 3,525 (مديونية 138,525) ، فبراير 28 × 138.525 = 3,878.70 (142,403.70).
     */
    #[DataProvider('overdraftProvider')]
    public function test_a_month_end_row_saved_after_a_same_day_movement_follows_it(string $facilityTable): void
    {
        [$statementsTable] = self::OVERDRAFTS[$facilityTable];
        $facilityId = $this->makeOverdraft($facilityTable);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $sameDay = $this->movement($facilityTable, $facilityId, '1999-01-31', 10000);
        DB::table($statementsTable)->where('id', $sameDay)->update(['priority' => 3]);
        $january = $this->monthEndRow($facilityTable, $facilityId, '1999-01-31');
        $february = $this->monthEndRow($facilityTable, $facilityId, '1999-02-28');
        $this->chainSettle($facilityTable, $facilityId);
        $this->chainSettle($facilityTable, $facilityId);

        $this->createMovement($facilityTable, $facilityId, '1999-01-10', 25000);

        $this->assertEqualsWithDelta(3525, (float) $this->row($facilityTable, $january)->credit, 0.01);
        $this->assertEqualsWithDelta(-138525, (float) $this->row($facilityTable, $january)->end_balance, 0.01);
        $this->assertEqualsWithDelta(-142403.70, (float) $this->row($facilityTable, $february)->end_balance, 0.01);
    }

    /**
     * صف آخر الشهر اللي اتنقل جوه شهره بياخد فايدة حركة اتحفظت بعد تاريخه الجديد.
     * 100,000 يوم 1-1 والصف على 1-28: 27 × 100 = 2,700. سحب 10,000 يوم 1-30 بيشيل يومين
     * فايدة على المديونية بعد صف 1-28 ، والصف ده شايل فايدة يناير كلها (قرارك 2026-12-06):
     * x = 2,700 + 2 × (100,000 + x) / 1,000 ، يعني x = 2,900 / 0.998 = 2,905.81.
     */
    #[DataProvider('overdraftProvider')]
    public function test_a_month_end_row_moved_inside_its_month_takes_a_later_movement(string $facilityTable): void
    {
        $facilityId = $this->makeOverdraft($facilityTable);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $january = $this->monthEndRow($facilityTable, $facilityId, '1999-01-28');
        $this->chainSettle($facilityTable, $facilityId);
        $this->assertEqualsWithDelta(2700, (float) $this->row($facilityTable, $january)->credit, 0.01);

        $this->createMovement($facilityTable, $facilityId, '1999-01-30', 10000);

        $this->assertEqualsWithDelta(2905.81, (float) $this->row($facilityTable, $january)->credit, 0.01);
    }

    /** حركة اتنقلت لشهر بعده بتاخد فايدتها معاها من صف آخر الشهر المنقول (الجولة التانية: فضل 2,905.81) */
    #[DataProvider('overdraftProvider')]
    public function test_a_movement_moved_to_the_next_month_leaves_the_moved_month_end_row(string $facilityTable): void
    {
        [$january, $drawing, $class] = $this->januaryMovedTo28th($facilityTable, $facilityId);

        $class::find($drawing)->handleFullDateAfterDateEdit('1999-02-03', 0, 10000);

        $this->assertEqualsWithDelta(2700, (float) $this->row($facilityTable, $january)->credit, 0.01);
    }

    /** حركة اتمسحت مابتسيبش فايدتها على صف آخر الشهر (الجولة التانية: فضل 2,905.81) */
    #[DataProvider('overdraftProvider')]
    public function test_a_deleted_movement_leaves_the_month_end_row(string $facilityTable): void
    {
        [$january, $drawing, $class] = $this->januaryMovedTo28th($facilityTable, $facilityId);

        $class::find($drawing)->delete();

        $this->assertEqualsWithDelta(2700, (float) $this->row($facilityTable, $january)->credit, 0.01);
    }

    /**
     * تغيير كبير قبل صف آخر شهر منقول بيتحسب لحد ما الصف يساوي فايدة شهره. مرتين كانوا
     * بيسيبوه ناقص 20.54 بعد ما سحب 1-1 بقى 5,100,000 بدل 100,000.
     * x = 27 × 5,100 + 2 × (5,100,000 + x) / 1,000 ، يعني x = 147,900 / 0.998 = 148,196.39
     */
    #[DataProvider('overdraftProvider')]
    public function test_a_large_change_before_a_moved_month_end_row_is_worked_out_in_full(string $facilityTable): void
    {
        [$statementsTable, $foreignKey] = self::OVERDRAFTS[$facilityTable];
        [$january, , $class] = $this->januaryMovedTo28th($facilityTable, $facilityId);

        $class::query()->where($foreignKey, $facilityId)->where('date', '1999-01-01')->first()
            ->handleFullDateAfterDateEdit('1999-01-01', 0, 5100000);

        $credit = (float) $this->row($facilityTable, $january)->credit;
        $this->assertEqualsWithDelta(148196.39, $credit, 0.01);
        $this->assertEqualsWithDelta((float) DB::table($statementsTable)->where($foreignKey, $facilityId)
            ->whereBetween('date', ['1999-01-01', '1999-01-31'])->sum('interest_amount'), $credit, 0.01);
    }

    /** 100,000 يوم 1-1 ، صف آخر الشهر على 1-28 (2,700) ، وسحب 10,000 يوم 1-30 (2,905.81) */
    private function januaryMovedTo28th(string $facilityTable, ?int &$facilityId): array
    {
        [$statementsTable, , , $statementModel] = self::OVERDRAFTS[$facilityTable];
        $class = 'App\\Models\\'.$statementModel;
        $facilityId = $this->makeOverdraft($facilityTable);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $january = $this->monthEndRow($facilityTable, $facilityId, '1999-01-28');
        $this->chainSettle($facilityTable, $facilityId);
        $this->createMovement($facilityTable, $facilityId, '1999-01-30', 10000);
        $drawing = (int) DB::table($statementsTable)->where(self::OVERDRAFTS[$facilityTable][1], $facilityId)->where('date', '1999-01-30')->value('id');
        $this->assertEqualsWithDelta(2905.81, (float) $this->row($facilityTable, $january)->credit, 0.01);

        return [$january, $drawing, $class];
    }

    /**
     * عقد بيخلص 6-15 واتمد لـ 12-31: صف يونيو بيتنقل لـ 6-30 ، عشان فايدة آخر يونيو تتحسب في
     * يونيو مش في يوليو (الجولة التانية ، زي cashvero)
     */
    #[DataProvider('overdraftProvider')]
    public function test_extending_the_contract_moves_the_old_end_row_to_its_month_end(string $facilityTable): void
    {
        [$statementsTable, $foreignKey] = self::OVERDRAFTS[$facilityTable];
        $facilityId = $this->makeOverdraft($facilityTable);
        $facility = ('App\\Models\\'.self::FACILITY_MODELS[$facilityTable])::findOrFail($facilityId);
        $facility->handleEndOfMonthInterestForContractStatements('1999-01-01', '1999-06-15', $this->company->id);
        $juneRow = (int) DB::table($statementsTable)->where($foreignKey, $facilityId)->where('date', '1999-06-15')->value('id');

        $facility->handleEndOfMonthInterestForContractStatements('1999-01-01', '1999-12-31', $this->company->id);

        $june = DB::table($statementsTable)->where($foreignKey, $facilityId)->where('type', 'interest')
            ->whereBetween('date', ['1999-06-01', '1999-06-30'])->get(['id', 'date']);
        $this->assertCount(1, $june);
        $this->assertSame([$juneRow, '1999-06-30'], [(int) $june[0]->id, $june[0]->date]);
        $this->assertSame(12, DB::table($statementsTable)->where($foreignKey, $facilityId)->where('type', 'interest')->count());
    }

    /**
     * تقصير العقد بيشيل صفوف آخر الشهر اللي بقت بعد النهاية الجديدة. سحب 12-10 كان رصيده فيه فايدة
     * نوفمبر ، فبعد ما صف نوفمبر يتشال لازم رصيده يبدأ من رصيد صف أكتوبر.
     *
     * @dataProvider overdraftProvider
     */
    public function test_shortening_the_contract_takes_the_removed_interest_out_of_later_balances(string $facilityTable): void
    {
        [$statementsTable, $foreignKey] = self::OVERDRAFTS[$facilityTable];
        $facilityId = $this->makeOverdraft($facilityTable);
        $facility = ('App\\Models\\'.self::FACILITY_MODELS[$facilityTable])::findOrFail($facilityId);
        $this->movement($facilityTable, $facilityId, '1999-01-01', 100000);
        $facility->handleEndOfMonthInterestForContractStatements('1999-01-01', '1999-12-31', $this->company->id);
        $drawing = $this->movement($facilityTable, $facilityId, '1999-12-10', 10000);
        $this->chainSettle($facilityTable, $facilityId);
        $this->chainSettle($facilityTable, $facilityId);
        $october = (int) DB::table($statementsTable)->where($foreignKey, $facilityId)->where('date', '1999-10-31')->value('id');

        $facility->handleEndOfMonthInterestForContractStatements('1999-01-01', '1999-10-31', $this->company->id);

        $this->assertSame(0, DB::table($statementsTable)->where($foreignKey, $facilityId)->where('type', 'interest')->where('date', '>', '1999-10-31')->count());
        $this->assertEqualsWithDelta(
            (float) $this->row($facilityTable, $october)->end_balance,
            (float) $this->row($facilityTable, $drawing)->beginning_balance,
            0.01
        );
    }

    /** نفس تقصير العقد في الـ LC: فايدة نوفمبر لازم تطلع من رصيد سحب 12-10 */
    public function test_shortening_an_lc_contract_takes_the_removed_interest_out_of_later_balances(): void
    {
        $facilityId = DB::table('letter_of_credit_facilities')->insertGetId([
            'company_id' => $this->company->id,
            'financial_institution_id' => $this->bankId,
            'name' => 'LC-MEI-'.uniqid(),
            'currency' => 'EGP',
            'limit' => 1000000,
            'contract_start_date' => '1999-01-01',
            'contract_end_date' => '1999-12-31',
            'interest_rate' => 36,
        ]);
        $drawing = fn (string $date, float $credit) => DB::table('lc_overdraft_bank_statements')->insertGetId([
            'company_id' => $this->company->id,
            'lc_facility_id' => $facilityId,
            'lc_issuance_id' => 0,
            'source' => 'lc-facility',
            'type' => 'credit',
            'priority' => 3,
            'interest_type' => 'normal',
            'date' => $date,
            'full_date' => $date.' 10:00:00',
            'limit' => 1000000,
            'debit' => 0,
            'credit' => $credit,
        ]);
        $settle = fn () => DB::table('lc_overdraft_bank_statements')->where('lc_facility_id', $facilityId)->orderBy('date')->orderBy('id')->pluck('id')
            ->each(fn ($id) => DB::table('lc_overdraft_bank_statements')->where('id', $id)->update(['updated_at' => now()]));
        $facility = \App\Models\LetterOfCreditFacility::findOrFail($facilityId);
        $drawing('1999-01-01', 100000);
        $facility->handleEndOfMonthInterestForOverdraft('1999-01-01', '1999-12-31', $this->company->id);
        $december = $drawing('1999-12-10', 10000);
        $settle();
        $settle();
        $october = (int) DB::table('lc_overdraft_bank_statements')->where('lc_facility_id', $facilityId)->where('date', '1999-10-31')->value('id');

        $facility->handleEndOfMonthInterestForOverdraft('1999-01-01', '1999-10-31', $this->company->id);

        $row = fn (int $id) => DB::table('lc_overdraft_bank_statements')->where('id', $id)->first();
        $this->assertSame(0, DB::table('lc_overdraft_bank_statements')->where('lc_facility_id', $facilityId)->where('type', 'interest')->where('date', '>', '1999-10-31')->count());
        $this->assertEqualsWithDelta((float) $row($october)->end_balance, (float) $row($december)->beginning_balance, 0.01);
    }

    /** نفس الحالة في الـ LC: كان بيعمل صف تاني في يونيو ، فالشهر يتحسب مرتين (الجولة التانية) */
    public function test_extending_an_lc_contract_keeps_one_row_in_the_old_end_month(): void
    {
        $facilityId = DB::table('letter_of_credit_facilities')->insertGetId([
            'company_id' => $this->company->id,
            'financial_institution_id' => $this->bankId,
            'name' => 'LC-MEI-'.uniqid(),
            'currency' => 'EGP',
            'limit' => 1000000,
            'contract_start_date' => '1999-01-01',
            'contract_end_date' => '1999-06-15',
            'interest_rate' => 36,
        ]);
        $facility = \App\Models\LetterOfCreditFacility::findOrFail($facilityId);
        $facility->handleEndOfMonthInterestForOverdraft('1999-01-01', '1999-06-15', $this->company->id);
        $juneRow = (int) DB::table('lc_overdraft_bank_statements')->where('lc_facility_id', $facilityId)->where('date', '1999-06-15')->value('id');

        $facility->handleEndOfMonthInterestForOverdraft('1999-01-01', '1999-12-31', $this->company->id);

        $june = DB::table('lc_overdraft_bank_statements')->where('lc_facility_id', $facilityId)->where('type', 'interest')
            ->whereBetween('date', ['1999-06-01', '1999-06-30'])->get(['id', 'date']);
        $this->assertCount(1, $june, 'one row in June');
        $this->assertSame([$juneRow, '1999-06-30'], [(int) $june[0]->id, $june[0]->date]);
    }

    /**
     * حركة LC اتمسحت بعد صف آخر الشهر في نفس شهره مابتسيبش فايدتها عليه. العقد بيخلص 1-20 فصف
     * يناير عليه ، وسحب 1-25 بعده. 100,000 من 1-1: 19 يوم × 100 = 1,900 بعد ما السحب يتمسح.
     */
    public function test_a_deleted_lc_movement_leaves_the_month_end_row(): void
    {
        $facilityId = DB::table('letter_of_credit_facilities')->insertGetId([
            'company_id' => $this->company->id,
            'financial_institution_id' => $this->bankId,
            'name' => 'LC-MEI-'.uniqid(),
            'currency' => 'EGP',
            'limit' => 1000000,
            'contract_start_date' => '1999-01-01',
            'contract_end_date' => '1999-01-20',
            'interest_rate' => 36,
        ]);
        $lcRow = fn (string $type, string $date, float $credit, string $interestType = 'normal') => DB::table('lc_overdraft_bank_statements')->insertGetId([
            'company_id' => $this->company->id,
            'lc_facility_id' => $facilityId,
            'lc_issuance_id' => 0,
            'source' => 'lc-facility',
            'type' => $type,
            'priority' => $type === 'interest' ? 1 : 3,
            'interest_type' => $interestType,
            'date' => $date,
            'full_date' => $date.($type === 'interest' ? ' 23:59:59' : ' 10:00:00'),
            'limit' => 1000000,
            'debit' => 0,
            'credit' => $credit,
        ]);
        $lcRow('credit', '1999-01-01', 100000);
        $january = $lcRow('interest', '1999-01-20', 0, 'end_of_month');
        $drawing = $lcRow('credit', '1999-01-25', 10000);
        foreach ([1, 2] as $pass) {
            DB::table('lc_overdraft_bank_statements')->where('lc_facility_id', $facilityId)->orderBy('date')->orderBy('id')->pluck('id')
                ->each(fn ($id) => DB::table('lc_overdraft_bank_statements')->where('id', $id)->update(['updated_at' => now()]));
        }
        $this->assertGreaterThan(1900.01, (float) DB::table('lc_overdraft_bank_statements')->where('id', $january)->value('credit'));

        \App\Models\LcOverdraftBankStatement::find($drawing)->delete();

        $this->assertEqualsWithDelta(1900, (float) DB::table('lc_overdraft_bank_statements')->where('id', $january)->value('credit'), 0.01);
    }

    /**
     * قرارك 2026-12-06: صف آخر الشهر في الحساب الجاري ممكن يتنقل لشهر تاني. شركة 92 بتسجل فايدة
     * أكتوبر يوم 1 نوفمبر ، اليوم اللي البنك بيقيدها فيه. المنع على الخمس أنواع overdraft بس
     */
    public function test_a_current_account_month_end_row_can_move_to_the_next_month(): void
    {
        $rowId = $this->currentAccountMonthEndRow(500);

        $this->editCurrentAccountRow($rowId, '1999-02-01', 777)->assertSessionMissing('fail');

        $row = DB::table('current_account_bank_statements')->where('id', $rowId)->first();
        $this->assertSame('1999-02-01', $row->date);
        $this->assertSame('end_of_month_final', $row->interest_type);
        $this->assertEqualsWithDelta(777, (float) $row->debit, 0.01);
    }

    /** قرارك 2026-12-06: القلم في الحساب الجاري بيثبّت الرقم حتى لو التاريخ بس اللي اتغير ، لأن نفس الطلب بيسجله في Odoo */
    public function test_a_current_account_date_only_edit_keeps_the_figure(): void
    {
        $rowId = $this->currentAccountMonthEndRow(500);

        $this->editCurrentAccountRow($rowId, '1999-01-28', 500)->assertSessionMissing('fail');

        $row = DB::table('current_account_bank_statements')->where('id', $rowId)->first();
        $this->assertSame('end_of_month_final', $row->interest_type);
        $this->assertEqualsWithDelta(500, (float) $row->debit, 0.01);
    }

    /** صف آخر شهر في حساب جاري مالوش حساب حقيقي ، فمفيش قيد Odoo بيتعمل. كله بيترجع بالـ transaction */
    private function currentAccountMonthEndRow(float $debit): int
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        // الحساب لازم يكون موجود: مولّد صفوف آخر الشهر بيقرا balance_date بتاعه
        DB::table('financial_institution_accounts')->insert([
            'id' => 999999003,
            'company_id' => $this->company->id,
        ]);
        $rowId = DB::table('current_account_bank_statements')->insertGetId([
            'company_id' => $this->company->id,
            'financial_institution_account_id' => 999999003,
            'money_received_id' => 0,
            'money_payment_id' => 0,
            'type' => 'interest',
            'interest_type' => 'end_of_month',
            'date' => '1999-01-31',
            'full_date' => '1999-01-31 23:59:59',
            'debit' => $debit,
            'credit' => 0,
        ]);
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');

        return $rowId;
    }

    private function editCurrentAccountRow(int $rowId, string $date, float $debit)
    {
        $user = User::create([
            'name' => 'Month End Interest '.uniqid(),
            'email' => 'month-end-interest-'.uniqid().'@example.test',
            'password' => bcrypt('secret-for-tests'),
            'company_id' => $this->company->id,
        ]);
        $user->assignRole('company-admin');
        $user->companies()->attach($this->company->id);
        $user->load('roles', 'permissions', 'companies');

        return $this->actingAs($user)->post(
            route('update.bank.statement.debit.or.credit', ['company' => $this->company->id]),
            [
                'statement_model_name' => 'CurrentAccountBankStatement',
                'statement_id' => $rowId,
                'credit' => '0',
                'debit' => (string) $debit,
                'date' => $date,
                'is_end_of_month_final' => 1,
            ]
        );
    }

    /** بيحفظ الصفوف تاني بالترتيب اللي الـ triggers بتربطهم بيه (التاريخ وبعدين الـ id) */
    private function chainSettle(string $facilityTable, int $facilityId): void
    {
        [$statementsTable, $foreignKey] = self::OVERDRAFTS[$facilityTable];
        DB::table($statementsTable)->where($foreignKey, $facilityId)->orderBy('date')->orderBy('id')->pluck('id')
            ->each(fn ($id) => DB::table($statementsTable)->where('id', $id)->update(['updated_at' => now()]));
    }

    /** حركة بتتحفظ من الـ model ، زي ما الشاشة بتعمل ، فالـ cascade بتاع التطبيق بيشتغل */
    private function createMovement(string $facilityTable, int $facilityId, string $date, float $drawn): void
    {
        [, $foreignKey, , $statementModel] = self::OVERDRAFTS[$facilityTable];
        ('App\\Models\\'.$statementModel)::create([
            'company_id' => $this->company->id,
            $foreignKey => $facilityId,
            'money_received_id' => 0,
            'type' => 'payment',
            'date' => $date,
            'limit' => 1000000,
            'debit' => 0,
            'credit' => $drawn,
        ]);
    }

    private function makeOverdraft(string $facilityTable, float $rate = 36): int
    {
        [, $foreignKey, $ratesTable] = self::OVERDRAFTS[$facilityTable];
        $row = [
            'company_id' => $this->company->id,
            'financial_institution_id' => $this->bankId,
            'account_number' => 'OD-MEI-'.uniqid(),
            'currency' => 'EGP',
            'limit' => 1000000,
            'contract_start_date' => '1999-01-01',
            'contract_end_date' => '1999-12-31',
        ];
        if ($facilityTable === 'fully_secured_overdrafts') {
            $row['cd_or_td_account_id'] = 0;
        }
        $facilityId = DB::table($facilityTable)->insertGetId($row);
        DB::table($ratesTable)->insert([
            'company_id' => $this->company->id,
            $foreignKey => $facilityId,
            'date' => '1999-01-01',
            'interest_rate' => $rate,
            'min_interest_rate' => 0,
        ]);

        return $facilityId;
    }

    private function movement(string $facilityTable, int $facilityId, string $date, float $drawn): int
    {
        [$statementsTable, $foreignKey] = self::OVERDRAFTS[$facilityTable];

        return DB::table($statementsTable)->insertGetId([
            'company_id' => $this->company->id,
            $foreignKey => $facilityId,
            'money_received_id' => 0,
            'type' => 'payment',
            'date' => $date,
            'full_date' => $date.' 10:00:00',
            'limit' => 1000000,
            'debit' => 0,
            'credit' => $drawn,
        ]);
    }

    private function monthEndRow(string $facilityTable, int $facilityId, string $date): int
    {
        [$statementsTable, $foreignKey] = self::OVERDRAFTS[$facilityTable];

        return DB::table($statementsTable)->insertGetId([
            'company_id' => $this->company->id,
            $foreignKey => $facilityId,
            'money_received_id' => 0,
            'type' => 'interest',
            'priority' => 1,
            'interest_type' => 'end_of_month',
            'date' => $date,
            'full_date' => $date.' 23:59:59',
            'limit' => 1000000,
            'debit' => 0,
            'credit' => 0,
        ]);
    }

    /** بيحفظ الصفوف تاني بالترتيب مرتين ، زي الـ cascade بتاع التطبيق */
    private function settle(string $facilityTable, int $facilityId): void
    {
        [$statementsTable, $foreignKey] = self::OVERDRAFTS[$facilityTable];
        foreach ([1, 2] as $pass) {
            DB::table($statementsTable)->where($foreignKey, $facilityId)
                ->orderBy('date')->orderBy('priority')->orderBy('id')->pluck('id')
                ->each(fn ($id) => DB::table($statementsTable)->where('id', $id)->update(['updated_at' => now()]));
        }
    }

    private function row(string $facilityTable, int $rowId): object
    {
        return DB::table(self::OVERDRAFTS[$facilityTable][0])->where('id', $rowId)->first();
    }

    /** $final false: الـ checkbox بتاع Final Result متشال ، فالـ flag مش بيتبعت خالص */
    private function editInterestRow(string $facilityTable, int $rowId, string $date, float $amount, bool $final = true)
    {
        $user = User::create([
            'name' => 'Month End Interest '.uniqid(),
            'email' => 'month-end-interest-'.uniqid().'@example.test',
            'password' => bcrypt('secret-for-tests'),
            'company_id' => $this->company->id,
        ]);
        $user->assignRole('company-admin');
        $user->companies()->attach($this->company->id);
        $user->load('roles', 'permissions', 'companies');

        // نفس اللي الـ modal بيبعته: الـ checkbox بتاع Final Result متعلم من الأول
        return $this->actingAs($user)->post(
            route('update.bank.statement.debit.or.credit', ['company' => $this->company->id]),
            array_merge([
                'statement_model_name' => self::OVERDRAFTS[$facilityTable][3],
                'statement_id' => $rowId,
                'credit' => (string) $amount,
                'date' => $date,
            ], $final ? ['is_end_of_month_final' => 1] : [])
        );
    }
}
