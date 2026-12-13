<?php

namespace App\Models\NonBankingService;

use App\Helpers\HStr;

use App\Models\Company;
use App\Models\Traits\Scopes\BelongsToCompany;
use App\Models\Traits\Scopes\NonBankingServices\BelongsToStudy;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $expense_name_id
 * @property string|null $expense_category
 * @property string|null $category_name
 * @property int|null $start_date
 * @property string|null $start_date_type start_date,operation_date in case of microfinance
 * @property int|null $end_date end date as index
 * @property string|null $interval
 * @property string|null $monthly_cost_of_unit
 * @property string|null $percentage_of
 * @property array<array-key, mixed>|null $revenue_stream_type
 * @property array<array-key, mixed>|null $stream_category_ids
 * @property string|null $monthly_percentage
 * @property string|null $payment_terms
 * @property array<array-key, mixed>|null $payment_amounts
 * @property array<array-key, mixed>|null $collection_statements
 * @property array<array-key, mixed>|null $withhold_statements
 * @property string|null $vat_rate
 * @property int $is_deductible
 * @property string|null $withhold_tax_rate
 * @property string|null $increase_interval
 * @property numeric $amount
 * @property array<array-key, mixed>|null $monthly_repeating_amounts
 * @property array<array-key, mixed>|null $withhold_amounts
 * @property string|null $vat_amounts
 * @property array<array-key, mixed>|null $expense_as_percentages
 * @property array<array-key, mixed>|null $total_vat
 * @property array<array-key, mixed>|null $total_after_vat
 * @property array<array-key, mixed>|null $withhold_payments
 * @property array<array-key, mixed>|null $net_payments_after_withhold
 * @property string|null $sensitivity_expense_as_percentages
 * @property array<array-key, mixed>|null $payload
 * @property int $model_id
 * @property string|null $model_name
 * @property int|null $study_id
 * @property string|null $expense_type
 * @property string|null $relation_name
 * @property array<array-key, mixed>|null $custom_collection_policy
 * @property int $company_id
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int $amortization_months
 * @property array<array-key, mixed>|null $position_ids
 * @property array<array-key, mixed>|null $increase_rates
 * @property int|null $branch_id
 * @property string|null $microfinance_allocation
 * @property-read \App\Models\Company|null $company
 * @property-read \App\Models\NonBankingService\Study|null $study
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereAmortizationMonths($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereBranchId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereCategoryName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereCollectionStatements($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereCompanyId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereCustomCollectionPolicy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereEndDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereExpenseAsPercentages($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereExpenseCategory($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereExpenseNameId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereExpenseType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereIncreaseInterval($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereIncreaseRates($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereInterval($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereIsDeductible($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereMicrofinanceAllocation($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereModelId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereModelName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereMonthlyCostOfUnit($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereMonthlyPercentage($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereMonthlyRepeatingAmounts($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereNetPaymentsAfterWithhold($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense wherePayload($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense wherePaymentAmounts($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense wherePaymentTerms($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense wherePercentageOf($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense wherePositionIds($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereRelationName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereRevenueStreamType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereSensitivityExpenseAsPercentages($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereStartDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereStartDateType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereStreamCategoryIds($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereStudyId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereTotalAfterVat($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereTotalVat($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereVatAmounts($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereVatRate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereWithholdAmounts($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereWithholdPayments($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereWithholdStatements($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\NonBankingService\Expense whereWithholdTaxRate($value)
 * @mixin \Eloquent
 */
class Expense extends Model
{
    use BelongsToStudy,BelongsToCompany;
    protected $guarded = ['id'];
    protected $connection ='non_banking_service';
    protected $casts = [
        'monthly_repeating_amounts'=>'array',
        'expense_as_percentages'=>'array',
        'payload'=>'array',
        'custom_collection_policy'=>'array',
        'revenue_stream_type'=>'array',
        'stream_category_ids'=>'array',
        'total_vat'=>'array',
        'total_after_vat'=>'array',
        'payment_amounts'=>'array',
        'collection_statements'=>'array',
        'net_payments_after_withhold'=>'array',
        'withhold_payments'=>'array',
        'withhold_amounts'=>'array',
		'position_ids'=>'array',
		'increase_rates'=>'array',
		'withhold_statements'=>'array',
    ];
        
    public function company()
    {
        return $this->belongsTo(Company::class, 'company_id', 'id');
    }
    public function model()
    {
        $modelName = '\App\Models\\'.$this->model_name ;
        return $this->belongsTo($modelName, 'model_id', 'id');
        
    }
    // public function getName()
    // {
    // 	return $this->name ;
    // }
    public function getExpenseNameId()
    {
        return $this->expense_name_id ;
    }
    public function getCategoryName()
    {
        return $this->category_name ;
    }
    public function getStartDateAsIndex()
    {
        return $this->start_date;
    }
    public function getStartDateFormatted()
    {
        return is_null($this->start_date) ? null : $this->getStartDateAsString($this->study);
    }
    public function getStartDateYearAndMonth()
    {
        $studyStartDate = $this->getStartDateFormatted() ;
        if (is_null($studyStartDate)) {
            return now()->format('Y-m');
        }
        return Carbon::make($studyStartDate)->format('Y-m');
    }
    public function getEndDateAsIndex()
    {
        return $this->end_date;
    }
    public function getEndDateFormatted()
    {
        return is_null($this->end_date) ? null : $this->getEndDateAsString($this->study);
    }
    public function getEndDateYearAndMonth()
    {
        $date = $this->getEndDateFormatted() ;
        if (is_null($date)) {
            return now()->format('Y-m');
        }
        return Carbon::make($date)->format('Y-m');
    }
    // public function getMonthlyAmount()
    // {
    //     return $this->monthly_amount ?: 0 ;
    // }
    public function getPaymentTerm()
    {
        return $this->payment_terms ;
    }
    public function getVatRate()
    {
        return $this->vat_rate ?: 0;
    }
    public function getWithholdTaxRate()
    {
        return $this->withhold_tax_rate?:0;
    }
    public function getIncreaseRateAtYearIndex($yearIndex)
    {
        return $this->increase_rates[$yearIndex-1] ?? 0;
    }
    public function getIncreaseInterval()
    {
        return $this->increase_interval ;
    }
    public function getPayloadAtDate(string $date)
    {
        
        return $this->payload[$date] ?? 0 ;
    }

    public function getRevenueStreamTypes():array
    {
        return (array)$this->revenue_stream_type ;
    }
    public function getMonthlyPercentage()
    {
        return $this->monthly_percentage ?:0;
    }
    public function getMonthlyCostOfUnit()
    {
        return $this->monthly_cost_of_unit ?:0;
    }
    public function getDepartment()
    {
        // this must be multiple
        return '';
    }
    public function getEmployee()
    {
        // this must be multiple
        return '';
    }
    public function getInterval()
    {
        return $this->interval ;
    }
    // public function getAllocationBaseOne()
    // {
    //     return $this->allocation_base_1 ;
    // }
    // public function getAllocationBaseTwo()
    // {
    //     return $this->allocation_base_2;
    // }

    // public function getAllocationBaseThree()
    // {
    //     return $this->allocation_base_3;
    // }
    // public function getConditionalTo()
    // {
    //     return $this->conditional_to ;
    // }
    // public function getConditionalValueA()
    // {
    //     return $this->conditional_value_a ;
    // }
    // public function getConditionalValueB()
    // {
    //     return $this->conditional_value_b ;
    // }
    public function getPaymentRate(int $rateIndex)
    {
        return array_values($this->custom_collection_policy ?? [])[$rateIndex] ?? 0 ;
    }
    public function getPaymentRateAtDueInDays($rateIndex)
    {
        return array_keys($this->custom_collection_policy ?? [])[$rateIndex] ?? 0 ;
    }
    public function isDeductible()
    {
        return $this->is_deductible;
    }
    public function getAmount()
    {
        return $this->amount ?: 0 ;
    }
    public function getExpenseCategory()
    {
        return $this->expense_category ;
    }
    public function getPercentageOf()
    {
        return $this->percentage_of;
    }
    public function getStreamCategoryIds():array
    {
        return (array)$this->stream_category_ids;
    }
    // public function position()
    // {
    //     return $this->belongsTo(Position::class, 'position_id', 'id');
    // }
    public function getPositionIds():array
    {
		return $this->position_ids ?: [];
    }
	public function getDepartmentIds():array 
	{
		$departmentIds = [];
		foreach($this->getPositionIds() as $positionId){
			$position = Position::find($positionId);
			if($position && $position->department){
				$departmentId = $position->department->id ;
				$departmentIds[$departmentId] = $departmentId;
			}
		}
		return array_values($departmentIds);
	}
    public function getAmortizationMonths():int
    {
        return $this->amortization_months?:12;
    }
    public static function getExpensePerContract(array $revenueStreamType, array $categoryIds, int $studyId, string $columnName , $debug= false ):array
    {
        $selectedRevenueStreamTypes = [];
        $hasLeasing = in_array('has_leasing', $revenueStreamType) ;
        $hasIjara = in_array('has_ijara_mortgage', $revenueStreamType) ;
        $hasReverseFactoring = in_array('has_reverse_factoring', $revenueStreamType) ;
        $hasPortfolioMortgage = in_array('has_portfolio_mortgage', $revenueStreamType) ;
        $hasDirectFactoring = in_array('has_direct_factoring', $revenueStreamType) ;
        $hasMicrofinance = in_array('has_micro_finance', $revenueStreamType) ;
        $hasConsumerfinance = in_array('has_consumer_finance', $revenueStreamType) ;
        
   //     $revenueStreamTypesWheres = [];
		
        if ($hasLeasing) {
            $selectedRevenueStreamTypes[] = Study::LEASING;
        }
        if ($hasIjara) {
            $selectedRevenueStreamTypes[] = Study::IJARA;
        }
        if ($hasReverseFactoring) {
            $selectedRevenueStreamTypes[] = Study::REVERSE_FACTORING;
        }
        if ($hasPortfolioMortgage) {
            $selectedRevenueStreamTypes[] = Study::PORTFOLIO_MORTGAGE;
        }
        if ($hasDirectFactoring) {
            $selectedRevenueStreamTypes[] = Study::DIRECT_FACTORING;
        }  if ($hasMicrofinance) {
            $selectedRevenueStreamTypes[] = Study::MICROFINANCE;
        }if ($hasConsumerfinance) {
            $selectedRevenueStreamTypes[] = Study::CONSUMER_FINANCE;
        }
		if(!count($selectedRevenueStreamTypes)){
			return [
				'result'=>[],
				'selectedRevenueStreamTypes'=>[]
			];
		}
	        $resultArr = DB::connection(NON_BANKING_SERVICE_CONNECTION_NAME)->table('revenue_contracts')
            ->where('study_id', $studyId)
            ->when(count($categoryIds), function (Builder $builder) use ($categoryIds) {
                $builder->whereIn('category_id', $categoryIds);
            })
            ->whereIn('revenue_type',$selectedRevenueStreamTypes)->pluck($columnName)->map(function ($item) {
                return (array)json_decode($item);
            })->toArray();
		
        return [
            'result'=>$resultArr ,
            'selectedRevenueStreamTypes'=>$selectedRevenueStreamTypes
        ];
    }
	public function getStartDateType()
	{
		return $this->start_date_type;
	}
	/**
	 * * العمود اللي قائمة الدخل بتقراه لمصروف (الجولة 2): المصروف اللي الـ VAT بتاعته قابلة للخصم بيتسجل قبل الـ VAT في كل
	 * * الأنواع ، والـ VAT أصل (Recoverable VAT في الميزانية). "% من" كان بيتقري من total_after_vat حتى لو قابلة للخصم.
	 * * مثال: عمولة 1,000 + VAT ‏14% قابلة للخصم → مصروف 1,000 (من expense_as_percentages) ، ومش 1,140.
	 */
	public static function incomeStatementColumn(string $relationName, mixed $isDeductible): string
	{
		if ($relationName === 'percentage_of_sales' && filter_var($isDeductible, FILTER_VALIDATE_BOOLEAN)) {
			return 'expense_as_percentages';
		}

		return self::getColumnMapping()[$relationName];
	}

	public static function getColumnMapping():array 
	{
		return [
            'one_time_expense'=>'payload',
            'percentage_of_sales'=>'total_after_vat',
            'fixed_monthly_repeating_amount'=>'monthly_repeating_amounts',
            'cost_per_unit'=>'monthly_repeating_amounts',
            'expense_per_employee'=>'monthly_repeating_amounts',
        ];
	}
	public function getMicrofinanceAllocation()
	{
		return $this->microfinance_allocation;
	}
		public function getDueDays():array 
	{
		$collections = (array)$this->custom_collection_policy;
		$result = [];
		foreach($collections as $dueDay => $rate){
			$result[] = $dueDay;
		}
		return $result;
	}
	public function getRates():array 
	{
		$collections = (array)$this->custom_collection_policy;
		$result = [];
		foreach($collections as $dueDay => $rate){
			$result[] = $rate;
		}
		return $result;
	}
	public function getStartDateAsString(Study $study)
	{
		return $study->getMonthFromStudyStart((int) $this->getStartDateAsIndex());
	}
	public function getEndDateAsString(Study $study)
	{
		// an expense that ended after a shortened study is calculated to the study end
		return $study->getDateFromDateIndex(min((int) $this->getEndDateAsIndex(), $study->getStudyEndDateAsIndex()));
	}
	/** the page shows the study end for a later end date and sends these back, so a save does not lose the real months */
	private static function monthsAfterStudyEnd(?self $expense, Study $study): array
	{
		return array_filter([
			'kept_start_date' => $expense?->getStartDateAsIndex(),
			'kept_end_date' => $expense?->getEndDateAsIndex(),
		], fn ($monthIndex) => (int) $monthIndex > $study->getStudyEndDateAsIndex());
	}
	/** the month to save: the kept one when the row still shows what the page opened with */
	public static function monthIndexOfRow(array $row, string $dateColumn, Study $study): ?int
	{
		$date = $row[$dateColumn] ?? null;
		$date = is_array($date) ? convertJsDateToDB($date['year'] ?? null, $date['month'] ?? null) : $date;
		if (! $date) {
			return null;
		}
		$monthIndex = $study->getMonthIndexFromStudyStart($date);
		$keptMonth = (int) ($row['kept_'.$dateColumn] ?? 0);
		$shownMonth = $dateColumn === 'end_date' ? min($keptMonth, $study->getStudyEndDateAsIndex()) : $keptMonth;

		return $keptMonth > $study->getStudyEndDateAsIndex() && $monthIndex === $shownMonth ? $keptMonth : $monthIndex;
	}
	public static function generateRow($expense,Study $study,bool $isOneTimeExpense , string $expenseType,array $revenueCategoriesPerRevenue,array $expenseNamesPerCategories , array $positionPerDepartments , array $increaseYearsFormatted)
	{
		 /**
		  * @var ?Expense $expense
		  */

		 $defaultIncreaseRates = array_fill_keys(array_keys($increaseYearsFormatted),0);
		return [
			'fixed_monthly_repeating_amount'=>[
				 'id'=>$expense ? $expense->id : 0,
					...self::monthsAfterStudyEnd($expense, $study),
                    'expense_category'=>$expense ? $expense->expense_category : '',
                    'expense_name_id'=>$expense ? $expense->expense_name_id : '',
					'filteredExpenseNamesOptions'=>$expense ? ($expenseNamesPerCategories[$expense->expense_category]??[])  : [],
					'amount'=>$expense? $expense->amount:null,//null is important as default // for monthly repeating and one time expense only
					'increase_rates'=>$expense && $expense->increase_rates? $expense->increase_rates:$defaultIncreaseRates, // for monthly repeating only
					'start_date'=>$expense ? formatDateForVueDatePicker($expense->getStartDateAsString($study)) : formatDateForVueDatePicker($study->getStudyStartDate()),
					 'end_date'=>$expense && !$isOneTimeExpense ? formatDateForVueDatePicker($expense->getEndDateAsString($study)) : formatDateForVueDatePicker($study->getEndDate()),
					 'vat_rate'=>$expense? $expense->vat_rate:0, // for monthly repeating only
					'withhold_tax_rate'=>$expense? $expense->withhold_tax_rate:0, // for monthly repeating only
					 'payment_terms'=>$expense ? $expense->payment_terms : 'cash',
                    'due_days'=>$expense ? $expense->getDueDays() : [],
                    'payment_rate'=>$expense ? $expense->getRates() : [],
					
			],
			'percentage_of_sales'=>[
					 'id'=>$expense ? $expense->id : 0,
					...self::monthsAfterStudyEnd($expense, $study),
                    'expense_category'=>$expense ? $expense->expense_category : '',
                    'expense_name_id'=>$expense ? $expense->expense_name_id : '',
					'filteredExpenseNamesOptions'=>$expense ? ($expenseNamesPerCategories[$expense->expense_category]??[])  : [],
					'percentage_of'=>$expense? $expense->percentage_of:null,
					'revenue_stream_type'=>$expense? $expense->revenue_stream_type:[],
					'stream_category_ids'=>$expense && $expense->stream_category_ids? convertArrayNumericValuesToStringValues($expense->stream_category_ids):[], 
					'filteredRevenueCategoriesOptions'=>$expense  ?  getOnlyFilterOptions($revenueCategoriesPerRevenue , $expense->revenue_stream_type?:[] ) : [],
					'monthly_percentage'=>$expense? $expense->monthly_percentage:0, 
					'start_date'=>$expense ? formatDateForVueDatePicker($expense->getStartDateAsString($study)) : formatDateForVueDatePicker($study->getStudyStartDate()),
					 'end_date'=>$expense && !$isOneTimeExpense ? formatDateForVueDatePicker($expense->getEndDateAsString($study)) : formatDateForVueDatePicker($study->getEndDate()),
					 'vat_rate'=>$expense? $expense->vat_rate:0, // for monthly repeating only
					'withhold_tax_rate'=>$expense? $expense->withhold_tax_rate:0, // for monthly repeating only
					 'payment_terms'=>$expense ? $expense->payment_terms : 'cash',
                    'due_days'=>$expense ? $expense->getDueDays() : [],
                    'payment_rate'=>$expense ? $expense->getRates() : [],
					
			],
			'cost_per_unit'=>[
					 'id'=>$expense ? $expense->id : 0,
					...self::monthsAfterStudyEnd($expense, $study),
                    'expense_category'=>$expense ? $expense->expense_category : '',
                    'expense_name_id'=>$expense ? $expense->expense_name_id : '',
					'filteredExpenseNamesOptions'=>$expense ? ($expenseNamesPerCategories[$expense->expense_category]??[])  : [],
					'revenue_stream_type'=>$expense? $expense->revenue_stream_type:[],
					'stream_category_ids'=>$expense && $expense->stream_category_ids? convertArrayNumericValuesToStringValues($expense->stream_category_ids):[], 
					'filteredRevenueCategoriesOptions'=>$expense  ?  getOnlyFilterOptions($revenueCategoriesPerRevenue , $expense->revenue_stream_type?:[] ) : [],
					'monthly_cost_of_unit'=>$expense? $expense->monthly_cost_of_unit:null, 
					'start_date'=>$expense ? formatDateForVueDatePicker($expense->getStartDateAsString($study)) : formatDateForVueDatePicker($study->getStudyStartDate()),
					 'end_date'=>$expense && !$isOneTimeExpense ? formatDateForVueDatePicker($expense->getEndDateAsString($study)) : formatDateForVueDatePicker($study->getEndDate()),
					 'vat_rate'=>$expense? $expense->vat_rate:0, // for monthly repeating only
					 'increase_rates'=>$expense && $expense->increase_rates? $expense->increase_rates:$defaultIncreaseRates,
					'withhold_tax_rate'=>$expense? $expense->withhold_tax_rate:0, // for monthly repeating only
					 'payment_terms'=>$expense ? $expense->payment_terms : 'cash',
                    'due_days'=>$expense ? $expense->getDueDays() : [],
                    'payment_rate'=>$expense ? $expense->getRates() : [],
					
			],
			'one_time_expense'=>[
					 'id'=>$expense ? $expense->id : 0,
					...self::monthsAfterStudyEnd($expense, $study),
                    'expense_category'=>$expense ? $expense->expense_category : '',
                    'expense_name_id'=>$expense ? $expense->expense_name_id : '',
					'filteredExpenseNamesOptions'=>$expense ? ($expenseNamesPerCategories[$expense->expense_category]??[])  : [],
					'amount'=>$expense? $expense->amount:null, 
					'amortization_months'=>$expense? $expense->amortization_months:12, 
					'start_date'=>$expense ? formatDateForVueDatePicker($expense->getStartDateAsString($study)) : formatDateForVueDatePicker($study->getStudyStartDate()),
					 'vat_rate'=>$expense? $expense->vat_rate:0, // for monthly repeating only
					'withhold_tax_rate'=>$expense? $expense->withhold_tax_rate:0, // for monthly repeating only
					 'payment_terms'=>$expense ? $expense->payment_terms : 'cash',
                    'due_days'=>$expense ? $expense->getDueDays() : [],
                    'payment_rate'=>$expense ? $expense->getRates() : [],
			],
			'expense_per_employee'=>[
					 'id'=>$expense ? $expense->id : 0,
					...self::monthsAfterStudyEnd($expense, $study),
                    'expense_category'=>$expense ? $expense->expense_category : '',
                    'expense_name_id'=>$expense ? $expense->expense_name_id : '',
					'filteredExpenseNamesOptions'=>$expense ? ($expenseNamesPerCategories[$expense->expense_category]??[])  : [],
					'department_ids'=>$departmentIds = $expense? $expense->getDepartmentIds():[],
					'position_ids'=>$expense && $expense->position_ids ? convertArrayNumericValuesToStringValues($expense->position_ids) :[], 
					'filteredPositionsOptions'=>$expense  ?  getOnlyFilterOptions($positionPerDepartments , $departmentIds ) : [],
					'monthly_cost_of_unit'=>$expense? $expense->monthly_cost_of_unit:null, 
					'start_date'=>$expense ? formatDateForVueDatePicker($expense->getStartDateAsString($study)) : formatDateForVueDatePicker($study->getStudyStartDate()),
					 'end_date'=>$expense && !$isOneTimeExpense ? formatDateForVueDatePicker($expense->getEndDateAsString($study)) : formatDateForVueDatePicker($study->getEndDate()),
					 'vat_rate'=>$expense? $expense->vat_rate:0, // for monthly repeating only
					'withhold_tax_rate'=>$expense? $expense->withhold_tax_rate:0, // for monthly repeating only
					 'payment_terms'=>$expense ? $expense->payment_terms : 'cash',
                    'due_days'=>$expense ? $expense->getDueDays() : [],
                    'payment_rate'=>$expense ? $expense->getRates() : [],
					'increase_rates'=>$expense && $expense->increase_rates? $expense->increase_rates:$defaultIncreaseRates, // for monthly repeating only
					
			],
			][$expenseType];
	
	}
	

}
