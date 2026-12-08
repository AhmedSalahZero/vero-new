<?php
namespace App\Http\Controllers;
use App\Http\Requests\StoreTdRenewalDateRequest;
use App\Models\Company;
use App\Models\TdRenewalDateHistory;
use App\Models\TimeOfDeposit;
use App\Traits\GeneralFunctions;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TimeOfDepositRenewalDateController
{
    use GeneralFunctions;

	/**
	 * * الرابط فيه الوديعة والتجديد ، والـ binding بيتأكد إن الاتنين تبع الشركة
	 * * بس. التجديد لازم يكون تبع الوديعة دي ، وإلا يتعدل تاريخ وديعة تانية
	 */
	private function abortUnlessRenewalOf(TimeOfDeposit $timeOfDeposit, TdRenewalDateHistory $history): void
	{
		abort_unless((int) $history->time_of_deposit_id === (int) $timeOfDeposit->id, 404);
	}

	/**
	 * * التاريخ بنفس شكل المتخزن (Y-m-d) ، زي ما setExpiryDateAttribute بيحفظه ،
	 * * عشان مقارنة التجديد المكرر تلاقيه لو اتبعت MM/DD/YYYY
	 */
	private function expiryDateFrom(Request $request): ?string
	{
		$expiryDate = $request->get('expiry_date');

		return $expiryDate ? Carbon::make($expiryDate)->format('Y-m-d') : $expiryDate;
	}
	public function index(Company $company,Request $request,TimeOfDeposit $timeOfDeposit)
	{
		$renewalDateHistories = $timeOfDeposit->renewalDateHistories;
        return view('reports.time-of-deposit.renewal-date.index', [
			'company'=>$company,
			'timeOfDeposit'=>$timeOfDeposit,
			'renewalDateHistories'=>$renewalDateHistories,
		]);
    }
	public function store(StoreTdRenewalDateRequest $request, Company $company, TimeOfDeposit $timeOfDeposit){
	
		$date = $request->get('renewal_date') ;
		$newInterestRate = $request->get('interest_rate');
		// $expiryDate = $timeOfDeposit->getRenewalDate();
		
		$expiryDate = $this->expiryDateFrom($request);
	
		
		
		$date = explode('/',$date);
		$month = $date[0];
		$day = $date[1];
		$year = $date[2];
		$renewalDate = $year.'-'.$month.'-'.$day ;
		/**
		 * * نفس التجديد مرتين كان بيعمل تاريخين وصفين فايدة في الكشف
		 */
		if($timeOfDeposit->renewalDateHistories->where('expiry_date',$expiryDate)->isNotEmpty()){
			return redirect()->back()->with('fail',__('This deposit was already renewed from :date.',['date'=>$expiryDate]));
		}
		/**
		 * * قيد فايدة التجديد بيتعمل على حساب الاستحقاق بحساب إيراد البنك ، فلازم
		 * * الربط يكون كامل قبل ما أي تاريخ أو صف يتكتب. الوديعة المسجلة رصيد
		 * * افتتاحي مالهاش قيد ، زي قبل كده
		 */
		if(!$timeOfDeposit->isOpeningBalance() && $error = $timeOfDeposit->interestOdooLinkError($expiryDate)){
			return redirect()->back()->with('fail',$error);
		}
		// $financialInstitution = $timeOfDeposit->financialInstitution;
		// $lgType = $timeOfDeposit->getLgType();
		// $transactionName = $timeOfDeposit->getTransactionName();
		// $financialInstitutionAccount = FinancialInstitutionAccount::findByAccountNumber($accountNumber,$company->id , $financialInstitution->id);
		
		/**
		 * * كل الكتابة في transaction واحدة وقيد أودو آخر خطوة فيها : لو أودو
		 * * وقع مفيش تاريخ ولا صف بيتكتب ، فإعادة المحاولة مابتترفضش كتجديد مكرر
		 */
		DB::transaction(function () use ($company, $timeOfDeposit, $expiryDate, $renewalDate, $newInterestRate) {
			if(!$timeOfDeposit->renewalDateHistories->count()){
				/**
				 * * في حالة اول مرة هنضيف تاريخ التجديد الاصلي اكنة تاريخ علشان نحتفظ بيه علشان ما يضيعش
				 */
				TdRenewalDateHistory::create([
					'company_id'=>$company->id ,
					// 'fees_amount'=>0,
					'renewal_date'=>$expiryDate,
					'interest_rate'=>$timeOfDeposit->getInterestRate(),
					'interest_amount'=>$timeOfDeposit->getInterestAmount(),
					'expiry_date'=>$timeOfDeposit->getStartDate(),
					'time_of_deposit_id'=>$timeOfDeposit->id,
				]);
			}
			$tdRenewalDateHistory = TdRenewalDateHistory::create([
				'company_id'=>$company->id ,
				// 'fees_amount'=>$renewalFeesAmount,
				'renewal_date'=>$renewalDate,
				'interest_rate'=>$newInterestRate,
				'expiry_date'=>$expiryDate,
				'time_of_deposit_id'=>$timeOfDeposit->id
			]);

			// $this->storeCommissionToCreditCurrentAccountBankStatement($tdRenewalDateHistory,$timeOfDeposit,$company,$expiryDate,$renewalDate,$transactionName,$lgType);
			// $financialInstitutionAccountOpeningBalance = $financialInstitutionAccount->getOpeningBalanceDate();
			// if(Carbon::make($expiryDate)->greaterThanOrEqualTo(Carbon::make($financialInstitutionAccountOpeningBalance))){
			// 	$timeOfDeposit->storeCurrentAccountCreditBankStatement($expiryDate,$renewalFeesAmount , $financialInstitutionAccount->id,0,1,__('Renewal Fees [ :lgType ] Transaction Name [ :transactionName ]'  ,['lgType'=>__($lgType,[],'en'),'transactionName'=>$transactionName],'en') , __('Renewal Fees [ :lgType ] Transaction Name [ :transactionName ]'  ,['lgType'=>__($lgType,[],'ar'),'transactionName'=>$transactionName],'ar'),true);
			// }
			$commentEn = __('Renewal For Time Deposit',[],'en');
			$commentAr = __('Renewal For Time Deposit',[],'ar');
			$renewalStatement = $timeOfDeposit->storeRenewalDebitCurrentAccount($expiryDate,$renewalDate,$newInterestRate,$commentEn,$commentAr);
			$interestAmount = (float) $renewalStatement->debit ;
			/**
			 * * مسح التجديد اللي بعده بيرجّع الوديعة للفايدة دي ، فلازم تتخزن
			 */
			$tdRenewalDateHistory->update(['interest_amount'=>$interestAmount]);
			$timeOfDeposit->update([
				'end_date'=>$renewalDate,
				'start_date'=>$expiryDate,
				'interest_rate'=>$newInterestRate,
				'interest_amount'=>$interestAmount,
				'actual_interest_amount'=>$interestAmount
			]);
			/**
			 * * القيد بيتخزن على صف الكشف نفسه زي الفايدة الدورية ، فالتعديل والمسح
			 * * بيلاقوه. storeRenewal القديمة كانت بتبعت سعر الفايدة كمبلغ ، و
			 * * حساب إيراد صفر ، والطرف المدين حساب الخصم مش حساب الاستحقاق
			 */
			if(!$timeOfDeposit->isOpeningBalance() && $interestAmount > 0){
				$timeOfDeposit->storePeriodInterestOdooRelations($renewalStatement,$expiryDate,$interestAmount);
			}
		});
		
		
		return redirect()->route('time.of.deposit.renewal.date',['company'=>$company->id,'timeOfDeposit'=>$timeOfDeposit->id]);
	}
	
	public function edit(Request $request , Company $company ,  TimeOfDeposit $timeOfDeposit , TdRenewalDateHistory $TdRenewalDateHistory){
		$this->abortUnlessRenewalOf($timeOfDeposit, $TdRenewalDateHistory);
		$renewalDateHistories = $timeOfDeposit->renewalDateHistories;
		/**
		 * * الفورم بيبعت المبلغ ده زي ما هو ، فلازم يبقى بالقروش ومن صف الكشف
		 * * نفسه. التجديدات القديمة اللي مالهاش صف بتاخد فايدة الوديعة
		 */
		$renewalStatement = $TdRenewalDateHistory->expiry_date ? $timeOfDeposit->renewalDebitCurrentAccount($TdRenewalDateHistory->expiry_date) : null ;
		$renewalInterestAmount = $renewalStatement ? (float) $renewalStatement->debit : (float) $timeOfDeposit->getInterestAmount();
        return view('reports.time-of-deposit.renewal-date.index', [
			'company'=>$company,
			'timeOfDeposit'=>$timeOfDeposit,
			'renewalDateHistories'=>$renewalDateHistories,
			'model'=>$TdRenewalDateHistory,
			'renewalInterestAmount'=>$renewalInterestAmount
		]);
	}
	public function update(StoreTdRenewalDateRequest $request , Company $company ,  TimeOfDeposit $timeOfDeposit  , TdRenewalDateHistory $TdRenewalDateHistory){
		$this->abortUnlessRenewalOf($timeOfDeposit, $TdRenewalDateHistory);
		$date = $request->get('renewal_date') ;
		$newInterestRate  = $request->get('interest_rate');
		// $renewalFeesAmount = $request->get('fees_amount');
		$date = explode('/',$date);
		$month = $date[0];
		$day = $date[1];
		$year = $date[2];
		$renewalDate = $year.'-'.$month.'-'.$day ;
		$expiryDate = $this->expiryDateFrom($request);
		$interestAmount = number_unformat($request->get('interest_amount'));

		/**
		 * * الصف بيتلاقى بتاريخ الاستحقاق المتخزن ، لأن اليوزر ممكن يغيّره في
		 * * الفورم. التجديدات القديمة اتسجلت من غير صف ، فبيتحدث التاريخ بس
		 */
		$renewalStatement = $TdRenewalDateHistory->expiry_date ? $timeOfDeposit->renewalDebitCurrentAccount($TdRenewalDateHistory->expiry_date) : null ;
		/**
		 * * القيد بيتعمل على حساب الصف نفسه ، مش حساب الاستحقاق الحالي بتاع
		 * * الوديعة (ممكن يكون اتغيّر بعد التجديد). ومفيش قيد لفايدة صفر
		 */
		$postsToOdoo = $renewalStatement && !$timeOfDeposit->isOpeningBalance() && $interestAmount > 0;
		$rowAccountId = $renewalStatement ? $renewalStatement->financial_institution_account_id : null ;
		if($postsToOdoo && $error = $timeOfDeposit->interestOdooLinkError($expiryDate, null, $rowAccountId)){
			return redirect()->back()->with('fail',$error);
		}
		/**
		 * * القيد الجديد آخر خطوة جوه الـ transaction : لو أودو وقع الصف والتاريخ
		 * * بيرجعوا زي ما كانوا ، ورقم القيد القديم بيرجع على الصف. فك قيد
		 * * اتفك قبل كده مابيقعش ، فإعادة المحاولة بتكمّل
		 */
		DB::transaction(function () use ($timeOfDeposit, $TdRenewalDateHistory, $renewalStatement, $postsToOdoo, $rowAccountId, $expiryDate, $renewalDate, $newInterestRate, $interestAmount) {
			if($renewalStatement){
				$timeOfDeposit->unlinkInterestOdooEntry($renewalStatement);
				$renewalStatement->handleFullDateAfterDateEdit($expiryDate,$interestAmount,0);
			}
			$TdRenewalDateHistory->update([
				'renewal_date'=>$renewalDate ,
				'expiry_date'=>$expiryDate,
				'interest_rate'=>$newInterestRate,
				'interest_amount'=>$interestAmount
			]);
			$timeOfDeposit->update([
				'end_date'=>$renewalDate,
				'start_date'=>$expiryDate,
				'interest_rate'=>$newInterestRate,
				'interest_amount'=>$interestAmount,
				'actual_interest_amount'=>$interestAmount
			]);
			if($postsToOdoo){
				$timeOfDeposit->storePeriodInterestOdooRelations($renewalStatement->fresh(),$expiryDate,$interestAmount,null,$rowAccountId);
			}
		});
		

		return redirect()->route('time.of.deposit.renewal.date',['company'=>$company->id,'timeOfDeposit'=>$timeOfDeposit->id]);
		
	}
	public function destroy(Request $request , Company $company ,  TimeOfDeposit $timeOfDeposit , TdRenewalDateHistory $TdRenewalDateHistory)
	{
		$this->abortUnlessRenewalOf($timeOfDeposit, $TdRenewalDateHistory);
		
		/**
		 * * المسح كان بيشيل التاريخ بس ويسيب صف الفايدة في الكشف وقيده في أودو
		 */
		$renewalStatement = $TdRenewalDateHistory->expiry_date ? $timeOfDeposit->renewalDebitCurrentAccount($TdRenewalDateHistory->expiry_date) : null ;
		if($renewalStatement){
			$timeOfDeposit->deletePeriodInterest($renewalStatement);
		}
		$TdRenewalDateHistory->delete();
		$timeOfDeposit = $timeOfDeposit->refresh();
		$lastHistory = $timeOfDeposit->renewalDateHistories->last();
		$expiryDate = $lastHistory->expiry_date ;
		$renewalDate = $lastHistory->renewal_date ;
		$interestRate = $lastHistory->interest_rate ;
		$interestAmount = $lastHistory->interest_amount ;
		
		// $interestAmount = $timeOfDeposit->calculateInterestAmount($expiryDate,$renewalDate,$interestRate);
		$timeOfDeposit->update([
			'end_date'=>$renewalDate ,
			'start_date'=>$expiryDate,
			'interest_rate'=>$interestRate,
			'interest_amount'=>$interestAmount,
			'actual_interest_amount'=>$interestAmount
			]) ; 
			/**
			 * * لو معدش فاضل غيرها دا معناه انه حذف تاني عنصر وبالتالي العنصر الاول اللي معتش فاضل غيره هو الديو ديت الاصلي ففي الحاله
			 * * دي هنحذفه معتش ليه لزمة
			 */
			if($timeOfDeposit->renewalDateHistories->count() == 1){
				$lastHistory->delete();
			}
		return redirect()->route('time.of.deposit.renewal.date',['company'=>$company->id,'timeOfDeposit'=>$timeOfDeposit->id]);
	}
	
}
