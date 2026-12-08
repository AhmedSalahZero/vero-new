<?php
namespace App\Http\Controllers;
use App\Http\Requests\StoreCertificateOfDepositRequest;
use App\Http\Requests\UpdateCertificateOfDepositRequest;
use App\Models\AccountType;
use App\Models\Bank;
use App\Models\Branch;
use App\Models\CertificatesOfDeposit;
use App\Models\Company;
use App\Models\CurrentAccountBankStatement;
use App\Models\FinancialInstitution;
use App\Services\Api\OdooService;
use App\Traits\GeneralFunctions;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

class CertificatesOfDepositsController
{
    use GeneralFunctions;
    protected function applyFilter(Request $request,Collection $collection):Collection{
		if(!count($collection)){
			return $collection;
		}
		$searchFieldName = $request->get('field');
		$dateFieldName =  'start_date' ; // change it 
		if($request->get('field') == 'end_date'){
			$dateFieldName = 'end_date';
		}
		
		
		$from = $request->get('from');
		$to = $request->get('to');
		$value = $request->query('value');
		$collection = $collection
		->when($request->has('value'),function($collection) use ($value,$searchFieldName){
			return $collection->filter(function($moneyReceived) use ($value,$searchFieldName){
				$currentValue = $moneyReceived->{$searchFieldName} ;
				if($searchFieldName == 'bank_id'){
					$currentValue = $moneyReceived->getBankName() ;  
				}
				return false !== stristr($currentValue , $value);
			});
		})
		->when($request->get('from') , function($collection) use($dateFieldName,$from){
			return $collection->where($dateFieldName,'>=',$from);
		})
		->when($request->get('to') , function($collection) use($dateFieldName,$to){
			return $collection->where($dateFieldName,'<=',$to);
		})
		->sortByDesc('id')->values();
		
		return $collection->values();
	}
	public function index(Company $company,Request $request,FinancialInstitution $financialInstitution)
	{
	
		
		$numberOfMonthsBetweenEndDateAndStartDate = 18 ;
		$currentType = $request->get('active',CertificatesOfDeposit::RUNNING);
		$filterDates = [];
		foreach(CertificatesOfDeposit::getAllTypes() as $type){
			$startDate = $request->has('startDate') ? $request->input('startDate.'.$type) : now()->subMonths($numberOfMonthsBetweenEndDateAndStartDate)->format('Y-m-d');
			$endDate = $request->has('endDate') ? $request->input('endDate.'.$type) : now()->format('Y-m-d');
			
			$filterDates[$type] = [
				'startDate'=>$startDate,
				'endDate'=>$endDate
			];
		}
		/**
		 * * start of running certificates deposits 
		 */
		$runningCertificatesOfDepositsStartDate = $filterDates[CertificatesOfDeposit::RUNNING]['startDate'] ?? null ;
		$runningCertificatesOfDepositsEndDate = $filterDates[CertificatesOfDeposit::RUNNING]['endDate'] ?? null ;
		$runningCertificatesOfDeposits = $financialInstitution->runningCertificatesOfDeposits ;
		$runningCertificatesOfDeposits =  $runningCertificatesOfDeposits->filterByStartDate($runningCertificatesOfDepositsStartDate,$runningCertificatesOfDepositsEndDate) ;
		$runningCertificatesOfDeposits =  $currentType == CertificatesOfDeposit::RUNNING ? $this->applyFilter($request,$runningCertificatesOfDeposits):$runningCertificatesOfDeposits ;
		/**
		 * * end of running certificates deposits 
		 */
		
		 
		 
		 /**
		 * * start of matured certificates deposits 
		 */
		$maturedCertificatesOfDepositsStartDate = $filterDates[CertificatesOfDeposit::MATURED]['startDate'] ?? null ;
		$maturedCertificatesOfDepositsEndDate = $filterDates[CertificatesOfDeposit::MATURED]['endDate'] ?? null ;
		$maturedCertificatesOfDeposits = $financialInstitution->maturedCertificatesOfDeposits ;
		$maturedCertificatesOfDeposits =  $maturedCertificatesOfDeposits->filterByStartDate($maturedCertificatesOfDepositsStartDate,$maturedCertificatesOfDepositsEndDate) ;
		$maturedCertificatesOfDeposits =  $currentType == CertificatesOfDeposit::MATURED ? $this->applyFilter($request,$maturedCertificatesOfDeposits):$maturedCertificatesOfDeposits ;
		/**
		 * * end of matured certificates deposits 
		 */
		
		 
		 
		 	 /**
		 * * start of broken certificates deposits 
		 */
		$brokenCertificatesOfDepositsStartDate = $filterDates[CertificatesOfDeposit::BROKEN]['startDate'] ?? null ;
		$brokenCertificatesOfDepositsEndDate = $filterDates[CertificatesOfDeposit::BROKEN]['endDate'] ?? null ;
		$brokenCertificatesOfDeposits = $financialInstitution->brokenCertificatesOfDeposits ;
		$brokenCertificatesOfDeposits =  $brokenCertificatesOfDeposits->filterByStartDate($brokenCertificatesOfDepositsStartDate,$brokenCertificatesOfDepositsEndDate) ;
		$brokenCertificatesOfDeposits =  $currentType == CertificatesOfDeposit::BROKEN ? $this->applyFilter($request,$brokenCertificatesOfDeposits):$brokenCertificatesOfDeposits ;
		/**
		 * * end of broken certificates deposits 
		 */
		
		 
		
		$searchFields = [
			CertificatesOfDeposit::RUNNING=>[
				'start_date'=>__('Start Date'),
				'end_date'=>__('End Date'),
				'account_number'=>__('Account Number'),
				'currency'=>__('Currency'),
			],
			CertificatesOfDeposit::MATURED=>[
				'start_date'=>__('Start Date'),
				'end_date'=>__('End Date'),
				'account_number'=>__('Account Number'),
				'currency'=>__('Currency'),
			],
			CertificatesOfDeposit::BROKEN=>[
				'start_date'=>__('Start Date'),
				'end_date'=>__('End Date'),
				'account_number'=>__('Account Number'),
				'currency'=>__('Currency'),
			]
		];
		
		 
		$models = [
			CertificatesOfDeposit::RUNNING =>$runningCertificatesOfDeposits ,
			CertificatesOfDeposit::MATURED =>$maturedCertificatesOfDeposits ,
			CertificatesOfDeposit::BROKEN =>$brokenCertificatesOfDeposits ,
		];
		
        return view('reports.certificates-of-deposit.index', [
			'company'=>$company,
			'filterDates'=>$filterDates,
			'financialInstitution'=>$financialInstitution,
			'searchFields'=>$searchFields,
			'models'=>$models
		]);
    }
	
	public function create(Company $company,FinancialInstitution $financialInstitution)
	{
		$banks = Bank::pluck('view_name','id');
		$selectedBranches =  Branch::getBranchesForCurrentCompany($company->id) ;
		/**
		 * * عباره عن حساب جاري فقط
		 */
		$accounts = $financialInstitution->accounts ;
        return view('reports.certificates-of-deposit.form',[
			'banks'=>$banks,
			'selectedBranches'=>$selectedBranches,
			'financialInstitution'=>$financialInstitution,
			'accounts'=>$accounts
		]);
    }
	public function getCommonDataArr():array 
	{
		return ['start_date','account_number','amount','end_date','currency','interest_rate','interest_amount','maturity_amount_added_to_account_id','odoo_code','deducted_from_account_id','is_at_maturity'];
	}
	public function store(Company $company  ,FinancialInstitution $financialInstitution, StoreCertificateOfDepositRequest $request){
		
		$data = $request->only( $this->getCommonDataArr());
		foreach(['start_date','end_date'] as $dateField){
			$data[$dateField] = $request->get($dateField) ? Carbon::make($request->get($dateField))->format('Y-m-d'):null;
		}
		$data['created_by'] = auth()->user()->id ;
		$data['company_id'] = $company->id ;
		$data['interest_amount'] = number_unformat($request->get('interest_amount')) ;
		$odooCode = $request->get('odoo_code') ;
		if($company->hasOdooIntegrationCredentials() && $odooCode ){
			$odooService = new OdooService($company);
			$odooCode = $request->get('odoo_code');
			$chartOfAccountId = $odooService->getChartOfAccountIdFromOdooCode($odooCode);
			$data['odoo_id'] = $chartOfAccountId ; 
			$data['journal_id'] =$odooService->getJournalIdFromChartOfAccountId($chartOfAccountId) ;
		}
		$deductedFromAccountId = $request->get('deducted_from_account_id',0) ;
		
		$model=$financialInstitution->certificatesOfDeposits()->create($data);
		/**
		 * @var CertificatesOfDeposit $model
		 */
		$model->handleDeductedForBankStatement($financialInstitution->id,$data['start_date'],number_unformat($request->get('amount')),$company->id,$deductedFromAccountId,$request->get('account_number'));
		$model->handleTdOrCdStoreDepositForOdoo(false);
		$type = $request->get('type',CertificatesOfDeposit::RUNNING);
		$activeTab = $type ; 
		
		return redirect()->route('view.certificates.of.deposit',['company'=>$company->id,'financialInstitution'=>$financialInstitution->id,'active'=>$activeTab])->with('success',__('Data Store Successfully'));
		
	}
	
	public function edit(Company $company , Request $request , FinancialInstitution $financialInstitution , CertificatesOfDeposit $certificatesOfDeposit){
		$accounts = $financialInstitution->accounts ;
        return view('reports.certificates-of-deposit.form',[
			'financialInstitution'=>$financialInstitution,
			'model'=>$certificatesOfDeposit,
			'accounts'=>$accounts
		]);
		
	}
	
	public function update(Company $company , UpdateCertificateOfDepositRequest $request , FinancialInstitution $financialInstitution,CertificatesOfDeposit $certificatesOfDeposit){
		$deductedFromAccountId = $request->get('deducted_from_account_id',0) ;
		$accountNumberHasChanged = $deductedFromAccountId != $certificatesOfDeposit->getDeductedFromAccountId();
		$data['updated_by'] = auth()->user()->id ;
		$data = $request->only($this->getCommonDataArr());
		foreach(['start_date','end_date'] as $dateField){
			$data[$dateField] = $request->get($dateField) ? Carbon::make($request->get($dateField))->format('Y-m-d'):null;
		}
		$data['interest_amount'] = number_unformat($request->get('interest_amount')) ;
		$odooCode = $request->get('odoo_code') ;
		if($company->hasOdooIntegrationCredentials() && $odooCode ){
			$odooService = new OdooService($company);
			$odooCode = $request->get('odoo_code');
			$chartOfAccountId = $odooService->getChartOfAccountIdFromOdooCode($odooCode);
			$data['odoo_id'] = $chartOfAccountId ; 
			$data['journal_id'] =$odooService->getJournalIdFromChartOfAccountId($chartOfAccountId) ;
		}
		$certificatesOfDeposit->update($data);
		$certificatesOfDeposit->deletePeriodicInterestRows();
	    $certificatesOfDeposit->handleDeductedForBankStatement($financialInstitution->id,$data['start_date'],number_unformat($request->get('amount')),$company->id,$deductedFromAccountId,$request->get('account_number'));
		$certificatesOfDeposit->handleTdOrCdStoreDepositForOdoo(false);
		$type = $request->get('type',CertificatesOfDeposit::RUNNING);
		$activeTab = $type ;
		return redirect()->route('view.certificates.of.deposit',['company'=>$company->id,'financialInstitution'=>$financialInstitution->id,'active'=>$activeTab])->with('success',__('Item Has Been Updated Successfully'));
	}
	public function destroy(Company $company , FinancialInstitution $financialInstitution , CertificatesOFDeposit $certificatesOfDeposit)
	{
		$certificatesOfDeposit->deletePeriodInterestAmounts();
		$certificatesOfDeposit->deleteOdooRelations(false);
		$certificatesOfDeposit->deleteStatementRowsOfEveryAccount();
		$certificatesOfDeposit->delete();
		return redirect()->back()->with('success',__('Item Has Been Delete Successfully'));
	}
	
	public function applyPeriodInterest(Company $company,Request $request,FinancialInstitution $financialInstitution,CertificatesOfDeposit $certificatesOfDeposit)
	{
		$periodInterestAmount = number_unformat($request->get('periodic_interest_amount')) ;
		$periodInterestDate = $request->get('periodic_interest_date') ;
		if(!$periodInterestDate){
			return redirect()->back()->with('fail',__('Period Interest Date Is Required'));
		}
		/**
		 * * ممنوع تتكتب حركة في الكشف بتاريخ قبل رصيد أول المدة بتاع
		 * * الحساب — دي كانت بتخلي الكشف يبدأ برصيد مش الافتتاحي
		 */
		if ($error = $certificatesOfDeposit->getDateBeforeAccountOpeningError($periodInterestDate)) {
			return redirect()->back()->with('fail', $error);
		}
		if ($periodInterestAmount > 0 && $error = $certificatesOfDeposit->periodInterestError($periodInterestDate)) {
			return redirect()->back()->with('fail', $error);
		}
		$certificatesOfDeposit->applyPeriodicInterestInStatement($financialInstitution,$periodInterestAmount,$periodInterestDate);
		$type = $request->get('type',CertificatesOfDeposit::RUNNING);
		$activeTab = $type ;
		return redirect()->route('view.certificates.of.deposit',['company'=>$company->id,'financialInstitution'=>$financialInstitution->id,'active'=>$activeTab])->with('success',__('Item Has Been Updated Successfully'));
	}
	public function viewPeriodInterest(Company $company,Request $request,FinancialInstitution $financialInstitution,CertificatesOfDeposit $certificatesOfDeposit)
	{
		$rows = CurrentAccountBankStatement::where('company_id',$company->id)->where('certificate_of_deposit_id',$certificatesOfDeposit->id)->where('is_period_cd_or_td_interest',1)->get();
		return view('reports.time-of-deposit.view-period-interests',['company'=>$company,'financialInstitution'=>$financialInstitution,'model'=>$certificatesOfDeposit,'rows'=>$rows]);
	}
	public function deletePeriodInterest(Company $company,Request $request,FinancialInstitution $financialInstitution,CertificatesOfDeposit $certificatesOfDeposit,CurrentAccountBankStatement $currentAccountBankStatement)
	{
		$certificatesOfDeposit->deletePeriodInterest($currentAccountBankStatement);
		return redirect()->back()->with('success',__('Item Has Been Updated Successfully'));
	}
	
	
	/**
	 * * هنا اليوزر هياكد انه نزله الفايدة المستحقة وبالتالي هنزلها في حسابه الجاري اللي هو اختارة من الفورمة
	 */
	public function applyDeposit(Company $company,Request $request,FinancialInstitution $financialInstitution,CertificatesOfDeposit $certificatesOfDeposit)
	{
		$actualDepositDate = Carbon::make($request->get('deposit_date')) ;
		if(!$actualDepositDate){
			return redirect()->back()->with('fail',__('Deposit Date Is Required'));
		}
		$actualDepositDate = $actualDepositDate->format('Y-m-d') ;
		/**
		 * * ممنوع تتكتب حركة في الكشف بتاريخ قبل رصيد أول المدة بتاع
		 * * الحساب — دي كانت بتخلي الكشف يبدأ برصيد مش الافتتاحي
		 */
		if ($error = $certificatesOfDeposit->getDateBeforeAccountOpeningError($actualDepositDate)) {
			return redirect()->back()->with('fail', $error);
		}
		$actualInterestAmount  = number_unformat($request->get('actual_interest_amount')) ;
		/**
		 * * حساب التسوية اللي اصل الوديعة هيترد عليه — اليوزر بيختاره من البوب اب
		 * * وقيمته الافتراضية هي حساب الخصم الاصلي لو كان موجود ، ولو الوديعة
		 * * opening balance
		 * * فا لازم يختاره هنا لان مافيش
		 * * deducted_from_account_id
		 */
		$settlementAccountId = $request->get('settlement_account_id') ;
		if(!$certificatesOfDeposit->isEligibleSettlementAccount($settlementAccountId,$financialInstitution->accounts)){
			return redirect()->back()->with('fail',__('Please Select A Valid Settlement Account'));
		}
		if($error = $certificatesOfDeposit->maturityOrBreakError($actualDepositDate,$actualInterestAmount,$settlementAccountId)){
			return redirect()->back()->with('fail',$error);
		}
		$certificateType = CertificatesOfDeposit::MATURED ;
		/**
		 * * الحالة والصفوف الأول وقيود أودو آخر خطوة ، جوه transaction واحدة : لو
		 * * أودو وقع الشهادة بترجع running من غير صفوف ، فإعادة المحاولة بتكمّل
		 */
		DB::transaction(function () use ($financialInstitution, $certificatesOfDeposit, $settlementAccountId, $actualDepositDate, $actualInterestAmount, $certificateType) {
			$certificatesOfDeposit->update([
				'settlement_account_id'=>$settlementAccountId,
				'deposit_date'=>$actualDepositDate,
				'actual_interest_amount'=>$actualInterestAmount,
				'status'=>$certificateType
			]);
			$accountType = AccountType::where('slug',AccountType::CURRENT_ACCOUNT)->first() ;
			$currentAccount = null ;
			if($actualInterestAmount > 0){
				$currentAccount = $certificatesOfDeposit->handleDebitStatement($financialInstitution->id , $accountType , $certificatesOfDeposit->getMaturityAmountAddedToAccountNumber() , null , $actualDepositDate,$actualInterestAmount,null,null,1,null,null,false,true);
			}
			$certificatesOfDeposit->handleDebitStatement($financialInstitution->id , $accountType , $certificatesOfDeposit->getMaturityAmountAddedToAccountNumber() , null , $actualDepositDate,$certificatesOfDeposit->getAmount());
			$certificatesOfDeposit->handleTdOrCdStoreDepositForOdoo(true,$actualDepositDate);
			if($currentAccount){
				$certificatesOfDeposit->storePeriodInterestOdooRelations($currentAccount,$actualDepositDate,$actualInterestAmount);
			}
		});
		return redirect()->route('view.certificates.of.deposit',['company'=>$company->id,'financialInstitution'=>$financialInstitution->id ,'active'=>$certificateType])->with('success',__('Certificate Has Been Marked As Matured'));
	}
	
	
	
		/**
	 * * هنا اليوزر هيعكس عملية التاكيد اللي كان اكدها اكنه عملها بالغلط فا هنرجع كل حاجه زي ما كانت ونحذف القيم اللي في جدول ال 
	 * * current account bank statements
	 */
	public function reverseDeposit(Company $company,Request $request,FinancialInstitution $financialInstitution,CertificatesOfDeposit $certificatesOfDeposit)
	{
		$certificateType = CertificatesOfDeposit::RUNNING ;
			$breakInterestStatement = $certificatesOfDeposit->currentAccountBankStatements->where('is_break_interest',1)->first();
		/**
		 * * الشهادة اللي مانزلش عليها فايدة مالهاش
		 * * break interest statement
		 * * ، وreverseOdooDeposit بتقبل null وبتفك قيد الأصل لوحده
		 */
		/**
		 * * فك قيود أودو آخر خطوة جوه نفس الـ transaction : لو أودو وقع الصفوف
		 * * والحالة بيرجعوا زي ما كانوا
		 */
		DB::transaction(function () use ($certificatesOfDeposit, $breakInterestStatement) {
			$certificatesOfDeposit->update([
				'settlement_account_id'=>null,
				'deposit_date'=>null,
				'actual_interest_amount'=>null,
				'status'=>CertificatesOfDeposit::RUNNING
			]);
			/**
			 * * الفوايد الدورية و التجديد و الخصم الأصلي بيفضلوا — يتحذف بس
			 * * اللي عملية الاستحقاق/الكسر عملته
			 */
			CurrentAccountBankStatement::deleteButTriggerChangeOnLastElement($certificatesOfDeposit->statementRowsFromMaturityOrBreak());
			$certificatesOfDeposit->reverseOdooDeposit($breakInterestStatement);
		});
		return redirect()->route('view.certificates.of.deposit',['company'=>$company->id,'financialInstitution'=>$financialInstitution->id ,'active'=>$certificateType])->with('success',__('Certificate Has Been Marked As Matured'));
	}
	
	
	/**
	 * * لو انت عملت شهادة ايداع في البنك تقدر تكسرها وتاخد قيمة الشهادة بتاعتك بس بيطبق عليك غرامة
	 */
	public function applyBreak(Company $company,Request $request,FinancialInstitution $financialInstitution,CertificatesOfDeposit $certificatesOfDeposit)
	{
		$breakDate = Carbon::make($request->get('break_date')) ;
		if(!$breakDate){
			return redirect()->back()->with('fail',__('Break Date Is Required'));
		}
		$breakDate = $breakDate->format('Y-m-d') ;
		/**
		 * * ممنوع تتكتب حركة في الكشف بتاريخ قبل رصيد أول المدة بتاع
		 * * الحساب — دي كانت بتخلي الكشف يبدأ برصيد مش الافتتاحي
		 */
		if ($error = $certificatesOfDeposit->getDateBeforeAccountOpeningError($breakDate)) {
			return redirect()->back()->with('fail', $error);
		}
		$breakInterestAmount  = $request->get('break_interest_amount') ;
		$breakChargeAmount  = $request->get('break_charge_amount',0) ;
		$amount  = $request->get('amount') ;
		/**
		 * * حساب التسوية اللي اصل الوديعة هيترد عليه — اليوزر بيختاره من البوب اب
		 * * وقيمته الافتراضية هي حساب الخصم الاصلي لو كان موجود ، ولو الوديعة
		 * * opening balance
		 * * فا لازم يختاره هنا لان مافيش
		 * * deducted_from_account_id
		 */
		$settlementAccountId = $request->get('settlement_account_id') ;
		if(!$certificatesOfDeposit->isEligibleSettlementAccount($settlementAccountId,$financialInstitution->accounts)){
			return redirect()->back()->with('fail',__('Please Select A Valid Settlement Account'));
		}
		if($error = $certificatesOfDeposit->maturityOrBreakError($breakDate,(float) number_unformat($breakInterestAmount),$settlementAccountId)){
			return redirect()->back()->with('fail',$error);
		}
		$certificateType = CertificatesOfDeposit::BROKEN ;
		/**
		 * * الحالة والصفوف الأول وقيود أودو آخر خطوة ، جوه transaction واحدة : لو
		 * * أودو وقع الشهادة بترجع running من غير صفوف ، فإعادة المحاولة بتكمّل
		 */
		DB::transaction(function () use ($company, $financialInstitution, $certificatesOfDeposit, $settlementAccountId, $breakDate, $breakInterestAmount, $breakChargeAmount, $amount, $certificateType) {
			$certificatesOfDeposit->update([
				'settlement_account_id'=>$settlementAccountId,
				'break_date'=>$breakDate,
				'break_interest_amount'=>$breakInterestAmount,
				'status'=>$certificateType,
				'break_charge_amount'=>$breakChargeAmount
			]);
			$accountType = AccountType::where('slug',AccountType::CURRENT_ACCOUNT)->first() ;
			/**
			 * * اول حاجه هنضيف دبت بقيمة الشهادة 
			 */
			if($amount > 0){
				$certificatesOfDeposit->handleDebitStatement($financialInstitution->id , $accountType , $certificatesOfDeposit->getMaturityAmountAddedToAccountNumber() , null , $breakDate,$amount);
			}
			/**
			 * * تاني حاجه هنضيف دبت بقيمة الفايدة
			 */
			$currentAccount = null ;
			if($breakInterestAmount > 0){
				/**
				 * * بتتعلم فايدة كسر وبيتعملها قيد أودو زي الوديعة بالظبط. قبل كده
				 * * كانت بتنزل في الكشف من غير قيد ، والعكس مكانش بيلاقيها
				 */
				$currentAccount = $certificatesOfDeposit->handleDebitStatement($financialInstitution->id , $accountType , $certificatesOfDeposit->getMaturityAmountAddedToAccountNumber() , null , $breakDate,$breakInterestAmount,null,null,1,null,null,false,true);
			}
			/**
			 * * واخيرا هنضيف كريدت بقيمة الرسوم الادارية
			 */
			if($breakChargeAmount){
				$certificatesOfDeposit->handleCreditStatement($company->id,$financialInstitution->id , $accountType , $certificatesOfDeposit->getMaturityAmountAddedToAccountNumber() , null , $breakDate,$breakChargeAmount);
			}
			$certificatesOfDeposit->handleTdOrCdStoreDepositForOdoo(true,$breakDate);
			if($currentAccount){
				$certificatesOfDeposit->storePeriodInterestOdooRelations($currentAccount,$breakDate,$breakInterestAmount);
			}
		});
		
		return redirect()->route('view.certificates.of.deposit',['company'=>$company->id,'financialInstitution'=>$financialInstitution->id ,'active'=>$certificateType])->with('success',__('Certificate Has Been Marked As Broken'));
	}
	
	
	/**
	 * * هنا اليوزر هيعكس عملية الكسر اللي كان اكدها اكنه عملها بالغلط فا هنرجع كل حاجه زي ما كانت ونحذف القيم اللي في جدول ال 
	 * * current account bank statements
	 */
	public function reverseBroken(Company $company,Request $request,FinancialInstitution $financialInstitution,CertificatesOfDeposit $certificatesOfDeposit)
	{
		$certificateType = CertificatesOfDeposit::RUNNING ;
		/**
		 * * فايدة الكسر بقى ليها قيد أودو ، فالعكس بيفكه هو وقيد أصل الشهادة
		 * * زي TimeOfDepositsController::reverseBroken()
		 */
		$breakInterestStatement = $certificatesOfDeposit->currentAccountBankStatements->where('is_break_interest',1)->first();
		/**
		 * * فك قيود أودو آخر خطوة جوه نفس الـ transaction : لو أودو وقع الصفوف
		 * * والحالة بيرجعوا زي ما كانوا ، وإعادة المحاولة بتكمّل
		 */
		DB::transaction(function () use ($certificatesOfDeposit, $breakInterestStatement) {
			$certificatesOfDeposit->update([
				'settlement_account_id'=>null,
				'break_date'=>null,
				'break_interest_amount'=>null,
				'break_charge_amount'=>null,
				'status'=>CertificatesOfDeposit::RUNNING
			]);
			/**
			 * * كان بيحذف كل صفوف الشهادة من غير أي فلتر — حتى الخصم الأصلي .
			 * * الفلوس لسه في الشهادة (رجعت running) فالخصم لازم يفضل ، و الفوايد
			 * * الدورية و التجديد أحداث مستقلة مالهاش علاقة بالكسر
			 */
			CurrentAccountBankStatement::deleteButTriggerChangeOnLastElement($certificatesOfDeposit->statementRowsFromMaturityOrBreak());
			$certificatesOfDeposit->reverseOdooDeposit($breakInterestStatement);
		});
		 
		return redirect()->route('view.certificates.of.deposit',['company'=>$company->id,'financialInstitution'=>$financialInstitution->id ,'active'=>$certificateType])->with('success',__('Certificate Has Been Marked As Matured'));
	}
}
