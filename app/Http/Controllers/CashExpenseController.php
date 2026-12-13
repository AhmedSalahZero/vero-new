<?php
namespace App\Http\Controllers;

use App\Http\Requests\MarkChequeAsPaidRequest;
use App\Http\Requests\StoreCashExpenseRequest;
use App\Models\AccountType;
use App\Models\Bank;
use App\Models\Branch;
use App\Models\CashExpense;
use App\Models\CashExpenseCategory;
use App\Models\CashExpenseCategoryName;
use App\Models\Company;
use App\Models\Currency;
use App\Models\FinancialInstitution;
use App\Models\ForeignExchangeRate;
use App\Models\OutgoingTransfer;
use App\Models\Partner;
use App\Models\PayableCheque;
use App\Services\Api\CashExpenseOdooService;
use App\Services\Api\OdooSync;
use App\Support\Locks\LockedRow;
use App\Traits\GeneralFunctions;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CashExpenseController
{
    use GeneralFunctions;
    // protected function applyFilter(Request $request,Collection $collection):Collection{
	// 	if(!count($collection)){
	// 		return $collection;
	// 	}
	// 	$searchFieldName = $request->get('field');
	// 	$dateFieldName = $searchFieldName === 'due_date' ? 'due_date' : 'payment_date';
	// 	if($searchFieldName =='payment_date'){
	// 		$dateFieldName = 'payment_date';
	// 	}
	// 	$from = $request->get('from');
	// 	$to = $request->get('to');
	// 	$value = $request->query('value');
	// 	$collection = $collection
	// 	->when($request->has('value'),function($collection) use ($value,$searchFieldName){
	// 		return $collection->filter(function($cashExpense) use ($value,$searchFieldName){
	// 			/**
	// 			 * @var CashExpense $cashExpense
	// 			 */
	// 			$currentValue = $cashExpense->{$searchFieldName} ;
	// 			$cashExpenseRelationName = dashesToCamelCase(Request('active')) ;
	// 			$relationRecord = $cashExpense->$cashExpenseRelationName ;
	// 			/**
	// 			 * * بمعني لو مالقناش القيمة في جدول ال
	// 			 * * cashExpense
	// 			 * * هندور عليها في العلاقه
	// 			 */
	// 			$currentValue = is_null($currentValue) && $relationRecord ? $relationRecord->{$searchFieldName}  :$currentValue ;
	// 			if($searchFieldName == 'delivery_branch_id'){
	// 				$currentValue = $cashExpense->getCashPaymentBranchName() ;
	// 			}
	// 			if($searchFieldName == 'delivery_bank_id'){
	// 				$currentValue = $cashExpense->payableCheque ? $cashExpense->payableCheque->getDeliveryBankName() :0 ;
	// 			}
	// 			return false !== stristr($currentValue , $value);
	// 		});
	// 	})
	// 	->when($request->get('from') , function($collection) use($dateFieldName,$from){
	// 		return $collection->where($dateFieldName,'>=',$from);
	// 	})
	// 	->when($request->get('to') , function($collection) use($dateFieldName,$to){
	// 		return $collection->where($dateFieldName,'<=',$to);
	// 	})
	// 	->sortByDesc('payment_date')->values();
	// 	return $collection;
	// }
	public function index(Company $company,Request $request)
	{
		// $company->load(['cashExpenses.payableCheque','cashExpenses.partner','cashExpenses.outgoingTransfer','cashExpenses.cashPayment.deliveryBranch','cashExpenses.cashExpenseCategoryName']);
		$paginationPerPage = GeneralFunctions::getPaginationLimit();
		$numberOfMonthsBetweenEndDateAndStartDate = 18 ;
		$activeTab = $request->get('active',CashExpense::CASH_PAYMENT) ;
		$filterDates = [];
		foreach(CashExpense::getAllTypes() as $type){
			$startDate = $request->has('startDate') ? $request->input('startDate.'.$type) : now()->subMonths($numberOfMonthsBetweenEndDateAndStartDate)->format('Y-m-d');
			$endDate = $request->has('endDate') ? $request->input('endDate.'.$type) : now()->format('Y-m-d');

			$filterDates[$type] = [
				'startDate'=>$startDate,
				'endDate'=>$endDate
			];
		}
		// cash
		$cashPaymentsStartDate = $filterDates[CashExpense::CASH_PAYMENT]['startDate'] ?? null ;
		$cashPaymentsEndDate = $filterDates[CashExpense::CASH_PAYMENT]['endDate'] ?? null ;


			// outgoing transfer
			$outgoingTransferStartDate = $filterDates[CashExpense::OUTGOING_TRANSFER]['startDate'] ?? null ;
			$outgoingTransferEndDate = $filterDates[CashExpense::OUTGOING_TRANSFER]['endDate'] ?? null ;

		/**
		 * * cheques in safe
		 */
		$payableChequesStartDate = $filterDates[CashExpense::PAYABLE_CHEQUE]['startDate'] ?? null ;
		$payableChequesEndDate = $filterDates[CashExpense::PAYABLE_CHEQUE]['endDate'] ?? null ;

		
		$cashPayments = $company->getCashExpenseCashPayments($cashPaymentsStartDate ,$cashPaymentsEndDate ,$activeTab)->paginate($paginationPerPage,['*'],'cashPaymentsPage') ;

		$outgoingTransfer = $company->getCashExpenseOutgoingTransfer($outgoingTransferStartDate,$outgoingTransferEndDate,$activeTab)->paginate($paginationPerPage,['*'],'outgoingTransferPage') ;
		$payableCheques = $company->getCashExpensePayableCheques($payableChequesStartDate,$payableChequesEndDate,$activeTab)->paginate($paginationPerPage,['*'],'payableChequesPage') ;
		// $receivedRejectedChequesInSafe = $user->getReceivedRejectedChequesInSafe($chequesRejectedStartDate,$chequesRejectedEndDate);
		// $receivedChequesUnderCollection=  $user->getReceivedChequesUnderCollection($chequesUnderCollectionStartDate,$chequesUnderCollectionEndDate);
		// $collectedCheques=  $user->getCollectedCheques($chequesCollectedStartDate,$chequesCollectedEndDate);
		$financialInstitutionBanks = FinancialInstitution::onlyForCompany($company->id)->onlyBanks()->get();

		$accountTypes = AccountType::onlyCashAccounts()->get();
		// $cashPayments = $activeTab == CashExpense::CASH_PAYMENT ? $this->applyFilter($request,$cashPayments) :$cashPayments  ;
		// $outgoingTransfer = $activeTab === CashExpense::OUTGOING_TRANSFER ? $this->applyFilter($request,$outgoingTransfer) : $outgoingTransfer  ;


		// $payableCheques = $activeTab == CashExpense::PAYABLE_CHEQUE ? $this->applyFilter($request,$payableCheques) : $payableCheques;


		// $receivedRejectedChequesInSafe = $moneyType == CashExpense::CHEQUE_REJECTED ? $this->applyFilter($request,$receivedRejectedChequesInSafe) : $receivedRejectedChequesInSafe;

		// $receivedChequesUnderCollection=  $moneyType == CashExpense::CHEQUE_UNDER_COLLECTION ? $this->applyFilter($request,$receivedChequesUnderCollection) : $receivedChequesUnderCollection ;

		// $collectedCheques=  $moneyType == CashExpense::CHEQUE_COLLECTED ? $this->applyFilter($request,$collectedCheques) : $collectedCheques ;


		$payableChequesTableSearchFields = [
			'partner_id'=>__('Supplier Name'),
			'payment_date'=>__('Payment Date'),
			'cheque_number'=>__('Cheque Number'),
			'currency'=>__('Currency'),
			'delivery_bank_id'=>__('Payment Bank'),
			'due_date'=>__('Due Date'),
			'cheque_status'=>__('Status')
		];


	

		$outgoingTransferTableSearchFields = [
			// 'supplier_name'=>__('Supplier Name'),
			'expense_name'=>__('Expense Name'),
			'payment_date'=>__('Payment Date'),
			'delivery_bank_id'=>__('Payment Bank'),
			'paid_amount'=>__('Transfer Amount'),
			'currency'=>__('Currency'),
			'account_number'=>__('Account Number')
		];



		$payableCashTableSearchFields = [
			// 'supplier_name'=>__('Supplier Name'),
			'expense_name'=>__('Expense Name'),
			'payment_date'=>__('Payment Date'),
			'delivery_branch_name'=>__('Branch'),
			'paid_amount'=>__('Paid Amount'),
			'currency'=>__('Currency'),
			'receipt_number'=>__('Receipt Number')
		];





		// $accountTypes = AccountType::onlyCashAccounts()->get();
        return view('reports.cashExpenses.index', [
			'company'=>$company ,
			'payableCheques'=>$payableCheques,
			'cashPayments'=>$cashPayments,
			'payableChequesTableSearchFields'=>$payableChequesTableSearchFields,
			'outgoingTransfer'=>$outgoingTransfer,
			// 'receivedChequesUnderCollection'=>$receivedChequesUnderCollection,
			// 'chequesUnderCollectionTableSearchFields'=>$chequesUnderCollectionTableSearchFields ,
			'payableCashTableSearchFields'=>$payableCashTableSearchFields,
			'outgoingTransferTableSearchFields'=>$outgoingTransferTableSearchFields,
			'financialInstitutionBanks'=>$financialInstitutionBanks,
			'accountTypes'=>$accountTypes,
			// 'chequesRejectedTableSearchFields'=>$chequesRejectedTableSearchFields,
			// 'receivedRejectedChequesInSafe'=>$receivedRejectedChequesInSafe,
			// 'collectedCheques'=>$collectedCheques,
			// 'collectedChequesTableSearchFields'=>$collectedChequesTableSearchFields,
			'filterDates'=>$filterDates,

		]);
        // return view('reports.cashExpenses.index', compact('financialInstitutionBanks','accountTypes'));
    }

	public function create(Company $company,$supplierInvoiceId = null)
	{
		$contractsRelationName = 'contracts' ;
		
		$currencies = getCurrencies();
		$viewName =  'reports.cashExpenses.form';
		$clientsWithContracts = Partner::onlyCompany($company->id)	->onlyCustomers()->onlyThatHaveContracts()->get();
		$accountTypes = AccountType::onlyCashAccounts()->get();
		$selectedBranches =  Branch::getBranchesForCurrentCompany($company->id) ;
		$financialInstitutionBanks = FinancialInstitution::onlyForCompany($company->id)->onlyBanks()->orderByBankName()->get();
	
		$cashExpenseCategories = CashExpenseCategory::where('company_id',$company->id)->orderBy('name','asc')->get()->formattedForSelect(true,'getId','getName');
        return view($viewName,[
			'clientsWithContracts'=>$clientsWithContracts,
			'contractsRelationName'=>$contractsRelationName,
			'financialInstitutionBanks'=>$financialInstitutionBanks,
			'cashExpenseCategories'=>$cashExpenseCategories,
			'selectedBranches'=>$selectedBranches,
			'singleModel'=>$supplierInvoiceId,
			'currencies'=>$currencies,
			'accountTypes'=>$accountTypes,
		]);
    }

	public function result(Company $company , Request $request){

		return view('reports.cashExpenses.form',[
		]);
	}

	public function store(Company $company , StoreCashExpenseRequest $request
	// , $inUpdateMode = false
	){
		/**
		 * * الحفظ كله جوه ترانزاكشن واحدة
		 * * وأي اتصال بأودو بيتنفذ بعد ما الترانزاكشن تكومِت (شوف OdooSync)
		 */
		return OdooSync::transaction(function () use ($company, $request) {
			return $this->storeWithinTransaction($company, $request);
		});
	}

	protected function storeWithinTransaction(Company $company , StoreCashExpenseRequest $request){
		$moneyType = $request->get('type');
		$bankId = null;
		$paymentBranchName = $request->get('delivery_branch_id') ;
		$data = $request->only(['type','odoo_id','payment_date','currency','cash_expense_category_name_id','user_comment','journal_entry_id','odoo_id']);
		$cashExpenseCategoryNameId= $request->get('cash_expense_category_name_id');
		$cashExpenseCategoryName = CashExpenseCategoryName::find($cashExpenseCategoryNameId);
		$subCategoryName = $cashExpenseCategoryName->getName();
		$date = Carbon::make($data['payment_date'])->format('Y-m-d');
		$currencyName = $data['currency'];
		$data['user_id'] = auth()->user()->id ;
		$data['company_id'] = $company->id ;
		$isCashPaymentOrOutgoingTransfer = $moneyType == CashExpense::CASH_PAYMENT || $moneyType == CashExpense::OUTGOING_TRANSFER;
		// $isCashExpense = $moneyType == CashExpense::CASH_PAYMENT  ;
		// $isOutgoingTransfer = $moneyType == $moneyType == CashExpense::OUTGOING_TRANSFER  ;
		
		$relationData = [];
		$relationName = null ;
		$exchangeRate =  number_unformat($request->input('exchange_rate.'.$moneyType,1)) ;
		
		$paidAmount = $request->input('paid_amount.'.$moneyType ,0) ;
		$paidAmount = unformat_number($paidAmount);
		

		$paidAmountInPayingCurrency = $paidAmount / $exchangeRate ;
		
		if($moneyType == CashExpense::CASH_PAYMENT){
			$relationData = $request->only(['receipt_number']) ;
			$relationData['delivery_branch_id'] = $this->generateBranchId($paymentBranchName,$company->id) ;
			$relationName = 'cashPayment';
		}
		elseif($moneyType ==CashExpense::OUTGOING_TRANSFER ){
			$relationName = 'outgoingTransfer';
			$bankId = $request->input('delivery_bank_id.'.CashExpense::OUTGOING_TRANSFER) ;
			$relationData = [
				'delivery_bank_id'=>$bankId,
				'actual_payment_date'=>$data['payment_date'],
				'account_number'=>$request->input('account_number.'.CashExpense::OUTGOING_TRANSFER),
				'account_type'=>$request->input('account_type.'.CashExpense::OUTGOING_TRANSFER),
				'is_bank_charges'=>$request->boolean('is_bank_charges')
			];
		}

		elseif($moneyType ==CashExpense::PAYABLE_CHEQUE ){
			$relationName = 'payableCheque';
			$bankId = $request->input('delivery_bank_id.'.CashExpense::PAYABLE_CHEQUE) ;
			$dueDate = $request->input('due_date') ;
			$relationData = [
				'due_date'=>$dueDate ,
				'actual_payment_date'=>$dueDate,
				'cheque_number'=>$request->input('cheque_number'),
				'delivery_bank_id'=>$bankId,
				'account_number'=>$request->input('account_number.'.CashExpense::PAYABLE_CHEQUE),
				'account_type'=>$request->input('account_type.'.CashExpense::PAYABLE_CHEQUE),
				'company_id'=>$company->id,
			];
		}
		$data['paid_amount'] = $paidAmount ;
		$amountInCurrency = $paidAmount ;
		$mainFunctionalCurrency = $company->getMainFunctionalCurrency();
		$amountInMainFunctionalCurrency = $currencyName != $mainFunctionalCurrency  ? $amountInCurrency * ForeignExchangeRate::getExchangeRateForCurrencyAndClosestDate($currencyName,$mainFunctionalCurrency,$date,$company->id) : $amountInCurrency ;
		
		$data['amount_in_invoice_currency'] = $paidAmountInPayingCurrency ;
		$data['exchange_rate'] =$exchangeRate ;
		/**
		 * @var CashExpense $cashExpense ;
		 */



		$cashExpense = CashExpense::create($data);
	
	

		 $relationData['company_id'] = $company->id ;
		 $cashExpense->$relationName()->create($relationData);
		 $cashExpense = $cashExpense->refresh();
		 
		$statementDate = $cashExpense->getStatementDate();
		$accountType = AccountType::find($request->input('account_type.'.$moneyType));
		$accountNumber = $request->input('account_number.'.$moneyType) ;
		$deliveryBranchId = $relationData['delivery_branch_id'] ?? null ;
		$cashExpense->handleCreditStatement($company->id , $bankId,$accountType,$accountNumber,$moneyType,$statementDate,$paidAmount,$deliveryBranchId,$currencyName);
		$contracts = $request->get('contracts',[]) ;
		$cashExpense->saveAllocations($contracts);
		
			
		 if($company->hasOdooIntegrationCredentials() && $isCashPaymentOrOutgoingTransfer
		 && $company->withinIntegrationDate($date)
		//  && !$inUpdateMode
		 ){
			/**
			 * * الاتصال بأودو بيتأجل لبعد ما الترانزاكشن تكومِت
			 * * لو أودو ضرب إيرور المصروف بيفضل محفوظ محليًا
			 * * وبيتسجل عليه synced_with_odoo = 0 مع سبب الفشل
			 */
			OdooSync::defer(function () use ($company, $cashExpense, $subCategoryName, $date, $amountInCurrency, $amountInMainFunctionalCurrency, $currencyName, $cashExpenseCategoryName) {
				$analytic_distribution = $cashExpense->formatAnalysisDistribution() ;
				$cashExpenseOdooService = new CashExpenseOdooService($company);
				$journalId = $cashExpenseOdooService->getJournalId($cashExpense) ;
				$creditOdooAccountId=$cashExpenseOdooService->getChartOfAccountId($cashExpense);
				$odooCurrencyId = Currency::getOdooId($currencyName);
				$debitOdooAccountId = $cashExpenseCategoryName->getOdooId();
				$userComment = $cashExpense->getUserComment();
				$result = $cashExpenseOdooService->createCashExpense($subCategoryName,$date,$amountInCurrency,$amountInMainFunctionalCurrency,$journalId,$odooCurrencyId,$debitOdooAccountId,$creditOdooAccountId,$analytic_distribution,null,null,false , $userComment);
				$cashExpense->account_bank_statement_line_id=$result['account_bank_statement_line_id'];
				$cashExpense->journal_entry_id=$result['journal_entry_id'];
				$cashExpense->odoo_reference=$result['reference'];
				$cashExpense->save();
			}, $cashExpense, 'Create Odoo cash expense');
		 }else{
			// cheques 
			$cashExpense->storeNonCustomerOrSupplierOdooExpense(false);
			
		 }
		 
	
		
		
		$activeTab = $moneyType;
		// if($inUpdateMode){
		// 	return $cashExpense;
		// }
		return response()->json([
			'redirectTo'=>route('view.cash.expense',['company'=>$company->id,'active'=>$activeTab])
		]);

	}

	public function edit(Company $company , Request $request , cashExpense $cashExpense ,$supplierInvoiceId = null){
		$currencies = getCurrencies();
		$contractsRelationName = 'contracts' ;
		$clientsWithContracts = Partner::onlyCompany($company->id)	->onlyCustomers()->onlyThatHaveContracts()->get();
		$cashExpenseCategories = CashExpenseCategory::where('company_id',$company->id)->get()->formattedForSelect(true,'getId','getName');
		$viewName =  'reports.cashExpenses.form';
		$banks = Bank::pluck('view_name','id');
		$selectedBranches =  Branch::getBranchesForCurrentCompany($company->id) ;
		$accountTypes = AccountType::onlyCashAccounts()->get();
		$financialInstitutionBanks = FinancialInstitution::onlyForCompany($company->id)->onlyBanks()->orderByBankName()->get();
        return view($viewName,[
			'banks'=>$banks,
			'clientsWithContracts'=>$clientsWithContracts,
			'contractsRelationName'=>$contractsRelationName,
			'cashExpenseCategories'=>$cashExpenseCategories,
			'selectedBranches'=>$selectedBranches,
			'accountTypes'=>$accountTypes,
			'financialInstitutionBanks'=>$financialInstitutionBanks,
			'model'=>$cashExpense,
			'singleModel'=>$supplierInvoiceId,
			'currencies'=>$currencies
		]);

	}
	public function viewAllocation(Company $company , Request $request , cashExpense $cashExpense){
		$currencies = getCurrencies();
		$contractsRelationName = 'contracts' ;
		$clientsWithContracts = Partner::onlyCompany($company->id)	->onlyCustomers()->onlyThatHaveContracts()->get();
		$cashExpenseCategories = CashExpenseCategory::where('company_id',$company->id)->get()->formattedForSelect(true,'getId','getName');
		$viewName =  'reports.cashExpenses.allocate_odoo_expense';
		//	$banks = Bank::pluck('view_name','id');
		//	$selectedBranches =  Branch::getBranchesForCurrentCompany($company->id) ;
	//	$accountTypes = AccountType::onlyCashAccounts()->get();
	//	$financialInstitutionBanks = FinancialInstitution::onlyForCompany($company->id)->onlyBanks()->get();
	return view($viewName,[
			// 'banks'=>$banks,
			'clientsWithContracts'=>$clientsWithContracts,
			'contractsRelationName'=>$contractsRelationName,
			'cashExpenseCategories'=>$cashExpenseCategories,
			// 'selectedBranches'=>$selectedBranches,
			// 'accountTypes'=>$accountTypes,
			// 'financialInstitutionBanks'=>$financialInstitutionBanks,
			'model'=>$cashExpense,
			// 'singleModel'=>$supplierInvoiceId,
			'currencies'=>$currencies
		]); 
	}
	public function postAllocation(Company $company , Request $request , cashExpense $cashExpense){
			$contracts = $request->get('contracts',[]) ;
			$cashExpense->contracts()->detach();
			$cashExpense->saveAllocations($contracts);
			 return response()->json([
			'redirectTo'=>route('odoo-expenses.index',['company'=>$company->id])
		]);
	}
	public function update(Company $company , StoreCashExpenseRequest $request , cashExpense $cashExpense){
		
		$newType = $request->get('type');
		// $accountNumber =  $request->input('account_number.'.$newType);
		$request->merge([
			// 'journal_entry_id'=>$cashExpense->journal_entry_id,
			// 'account_bank_statement_line_id'=>$cashExpense->account_bank_statement_line_id,
			'odoo_id'=>$cashExpense->odoo_id ,   // انا مش متاكد ان كان الكولوم دا محتاجينه ولا لا 
		]);
		
		// $accountNumberHasChanged = $cashExpense->getAccountNumber() != $accountNumber;
		/**
		 * * التعديل معمول كـ حذف ثم إنشاء
		 * * فلازم يكون كله في ترانزاكشن واحدة
		 */
		OdooSync::transaction(function () use ($company, $request, $cashExpense) {
			$cashExpense->deleteRelations();
			$cashExpense->delete();

			$this->storeWithinTransaction($company, $request);
		});

		 $activeTab = $newType;
		 return response()->json([
			'redirectTo'=>route('view.cash.expense',['company'=>$company->id,'active'=>$activeTab])
		]);
	}
	
	public function destroy(Company $company , CashExpense $cashExpense)
	{
		$activeTab = $cashExpense->getType();
		OdooSync::transaction(function () use ($cashExpense) {
			$cashExpense->deleteRelations();
			$cashExpense->delete();
		});
		return redirect()->route('view.cash.expense',['company'=>$company->id,'active'=>$activeTab])->with('success',__('Cash Expense Has Been Updated Successfully'));
	}
	protected function generateBranchId($nameOrId,$companyId){
		$branch = Branch::where('id',$nameOrId)->first();
			if(!$branch){
				$branch = Branch::create([
					'name'=>$nameOrId,
					'company_id'=>$companyId ,
					'created_by'=>auth()->user()->id
				]);
			}
			return $branch->id ;
	}
	/**
	 * * مودال «تم الدفع» بيبعت بـ ajax و بيعرض res.msg و بعدين يروح لـ res.pageLink
	 */
	private function chequeAlreadyPaidAnswer(Company $company, Request $request, string $message)
	{
		if($request->ajax()){
			return response()->json([
				'status'=>false ,
				'msg'=>$message,
				'pageLink'=>route('view.cash.expense',['company'=>$company->id,'active'=>CashExpense::PAYABLE_CHEQUE])
			]);
		}

		return redirect()->route('view.cash.expense',['company'=>$company->id,'active'=>CashExpense::PAYABLE_CHEQUE])->with('fail', $message);
	}

	public function markChequesAsPaid(Company $company,MarkChequeAsPaidRequest $request)
	{
		$cashExpenseIds = $request->get('cheques') ;
		$cashExpenseIds = is_array($cashExpenseIds) ? $cashExpenseIds :  explode(',',$cashExpenseIds);
		$data = $request->only(['actual_payment_date']);
		$data['status'] = PayableCheque::PAID;
		/**
		 * * نفس منع التكرار اللي في MoneyPaymentController::markChequesAsPaid
		 */
		$paidNumbers = PayableCheque::whereIn('cash_expense_id', $cashExpenseIds)->whereHas('cashExpense', fn ($query) => $query->where('company_id', $company->id))->where('status', PayableCheque::PAID)->pluck('cheque_number')->all();
		if ($paidNumbers !== []) {
			return $this->chequeAlreadyPaidAnswer($company, $request, __('These cheques are already marked as paid: :numbers. Nothing was saved.', ['numbers' => implode(', ', $paidNumbers)]));
		}
		$savedCount = 0;
		foreach($cashExpenseIds as $cashExpenseId){
			$cashExpense = CashExpense::where('company_id', $company->id)->findOrFail($cashExpenseId) ;
			/**
			 * @var CashExpense $cashExpense
			 */
			/**
			 * * نفس الباج اللي في MoneyPaymentController::markChequesAsPaid:
			 * * لو الارسال لاودو فشل كان التعديل المحلي بيفضل متسجل،
			 * * فالسيستم يقول الشيك مدفوع وأودو مسجلش حاجة. بلف التعديل
			 * * المحلي + اودو + تصحيح تاريخ الحركة في ترانزاكشن واحدة،
			 * * فأي فشل بيرجّع الشيك زي ما كان بالظبط ويقدر يعيد المحاولة.
			 *
			 * * كمان markPayableChequeAsPaidInOdoo() كانت بتتنادي من غير
			 * * أي شرط، حتى للشركات اللي مش مربوطة باودو اصلا — دلوقتي
			 * * اتقيّدت بـ hasOdooIntegrationCredentials() زي باقي المسارات.
			 */
			try {
				$alreadyPaid = DB::transaction(function () use ($cashExpense, $data, $company) {
					$cashExpense = LockedRow::reread($cashExpense);
					if (!$cashExpense->payableCheque->isPending()) {
						return true;
					}
					$cashExpense->payableCheque->update($data);

					if ($company->hasOdooIntegrationCredentials()) {
						$cashExpense->markPayableChequeAsPaidInOdoo();
					}

					if ($currentStatement = $cashExpense->getCurrentStatement()) {
						$currentStatement->handleFullDateAfterDateEdit($data['actual_payment_date'],$currentStatement->debit,$currentStatement->credit);
					}

					return false;
				});
			} catch (\Throwable $e) {
				$message = __('Error While Connecting With Odoo').' : '.$e->getMessage();
				if($request->ajax()){
					return response()->json([
						'status'=>false ,
						'msg'=>$message,
						'pageLink'=>route('view.cash.expense',['company'=>$company->id,'active'=>CashExpense::PAYABLE_CHEQUE])
					]);
				}

				return redirect()->route('view.cash.expense',['company'=>$company->id,'active'=>CashExpense::PAYABLE_CHEQUE])->with('fail', $message);
			}
			if ($alreadyPaid) {
				// Paid by another tab after the check above. The cheques before it in this batch are already saved.
				return $this->chequeAlreadyPaidAnswer($company, $request, __('Cheque :number was not saved because its status has already changed. Cheques saved before it: :count. Refresh the page to see the current status.', ['number' => $cashExpense->payableCheque->cheque_number, 'count' => $savedCount]));
			}
			$savedCount++;

		}
		if($request->ajax()){
			return response()->json([
				'status'=>true ,
				'msg'=>__('Good'),
				'pageLink'=>route('view.cash.expense',['company'=>$company->id,'active'=>CashExpense::PAYABLE_CHEQUE])
			]);
		}
		return redirect()->route('view.cash.expense',['company'=>$company->id,'active'=>CashExpense::PAYABLE_CHEQUE])->with('success', __('Item Has Been Updated Successfully'));

	}
	public function markOutgoingTransfersAsPaid(Company $company,Request $request)
	{
		$cashExpenseIds = $request->get('cheques') ;
		$cashExpenseIds = is_array($cashExpenseIds) ? $cashExpenseIds :  explode(',',$cashExpenseIds);
		$data = $request->only(['actual_payment_date']);
		$data['status'] = OutgoingTransfer::PAID;
		foreach($cashExpenseIds as $cashExpenseId){
			$cashExpense = CashExpense::find($cashExpenseId) ;
			$cashExpense->outgoingTransfer->update($data);
			if($currentStatement=$cashExpense->getCurrentStatement()){
				$currentStatement->handleFullDateAfterDateEdit(Carbon::make($data['actual_payment_date'])->format('Y-m-d'),$currentStatement->debit,$currentStatement->credit);

			}

		}
		if($request->ajax()){
			return response()->json([
				'status'=>true ,
				'msg'=>__('Good'),
				'pageLink'=>route('view.cash.expense',['company'=>$company->id,'active'=>CashExpense::OUTGOING_TRANSFER])
			]);
		}
		return redirect()->route('view.cash.expense',['company'=>$company->id,'active'=>CashExpense::OUTGOING_TRANSFER])->with('success', __('Item Has Been Updated Successfully'));

	}

	public function getAccountNumbersForAccountType(Company $company ,  Request $request ,  string $accountType,?string $selectedCurrency=null , ?int $financialInstitutionId = 0){
		$accountType = AccountType::find($accountType);
		$accountNumberModel =  ('\App\Models\\'.$accountType->getModelName())::getAllAccountNumberForCurrency($company->id , $selectedCurrency,$financialInstitutionId);
		return response()->json([
			'status'=>true ,
			'data'=>$accountNumberModel
		]);
	}
}
