<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use MaaleArna\Arna\Core\Domains\Finance\Http\Controllers\FinanceDimensionController;

$controller = \MaaleArna\Arna\Core\Domains\Finance\Http\Controllers\FinanceController::class;

Route::get('/entities', [$controller, 'entities'])->middleware('auth.permission:finance.entity.view')->name('entities.index');
Route::post('/entities', [$controller, 'createEntity'])->middleware('auth.permission:finance.entity.manage')->name('entities.store');

Route::get('/source-mappings', [$controller, 'sourceMappings'])->middleware('auth.permission:finance.entity.view')->name('source-mappings.index');
Route::post('/source-mappings', [$controller, 'requestSourceMapping'])->middleware('auth.permission:finance.entity.manage')->name('source-mappings.store');
Route::post('/source-mappings/{mappingId}/approve', [$controller, 'approveSourceMapping'])->whereNumber('mappingId')->middleware('auth.permission:finance.entity.manage')->name('source-mappings.approve');
Route::post('/source-mappings/{mappingId}/revoke', [$controller, 'revokeSourceMapping'])->whereNumber('mappingId')->middleware('auth.permission:finance.entity.manage')->name('source-mappings.revoke');

Route::get('/accounts', [$controller, 'accounts'])->middleware('auth.permission:finance.account.view')->name('accounts.index');
Route::post('/accounts', [$controller, 'createAccount'])->middleware('auth.permission:finance.account.manage')->name('accounts.store');

Route::get('/periods', [$controller, 'periods'])->middleware('auth.permission:finance.period.view')->name('periods.index');
Route::post('/periods', [$controller, 'createPeriod'])->middleware('auth.permission:finance.period.manage')->name('periods.store');
Route::post('/periods/{periodId}/close', [$controller, 'closePeriod'])->whereNumber('periodId')->middleware('auth.permission:finance.period.manage')->name('periods.close');

Route::get('/journals', [$controller, 'journals'])->middleware('auth.permission:finance.journal.view')->name('journals.index');
Route::post('/journals', [$controller, 'createJournal'])->middleware('auth.permission:finance.journal.create')->name('journals.store');
Route::post('/journals/{journalId}/cancel', [$controller, 'cancelJournal'])->whereNumber('journalId')->middleware('auth.permission:finance.journal.cancel')->name('journals.cancel');
Route::post('/journals/{journalId}/post', [$controller, 'postJournal'])->whereNumber('journalId')->middleware('auth.permission:finance.journal.post')->name('journals.post');
Route::post('/journals/{journalId}/reverse', [$controller, 'reverseJournal'])->whereNumber('journalId')->middleware('auth.permission:finance.journal.reverse')->name('journals.reverse');

Route::get('/trial-balance', [$controller, 'trialBalance'])->middleware('auth.permission:finance.report.view')->name('reports.trial-balance');
Route::get('/documents', [$controller, 'documentLinks'])->middleware('auth.permission:finance.document.view')->name('documents.index');
Route::get('/dimensions', [FinanceDimensionController::class, 'index'])->middleware('auth.permission:finance.dimension.view')->name('dimensions.index');
Route::post('/dimensions', [FinanceDimensionController::class, 'store'])->middleware('auth.permission:finance.dimension.manage')->name('dimensions.store');
Route::get('/dimensions/{dimensionId}/values', [FinanceDimensionController::class, 'values'])->whereNumber('dimensionId')->middleware('auth.permission:finance.dimension.view')->name('dimensions.values.index');
Route::post('/dimensions/{dimensionId}/values', [FinanceDimensionController::class, 'storeValue'])->whereNumber('dimensionId')->middleware('auth.permission:finance.dimension.manage')->name('dimensions.values.store');


$settlementController = \MaaleArna\Arna\Core\Domains\Finance\Http\Controllers\GovernancePenaltySettlementController::class;
Route::get('/governance-settlement/account-mappings', [$settlementController, 'accountMappings'])->middleware('auth.permission:finance.account.view')->name('governance-settlement.account-mappings.index');
Route::post('/governance-settlement/account-mappings', [$settlementController, 'requestAccountMapping'])->middleware('auth.permission:finance.governance_settlement.configure')->name('governance-settlement.account-mappings.store');
Route::post('/governance-settlement/account-mappings/{mappingId}/approve', [$settlementController, 'approveAccountMapping'])->whereNumber('mappingId')->middleware('auth.permission:finance.governance_settlement.approve')->name('governance-settlement.account-mappings.approve');
Route::post('/governance-settlement/account-mappings/{mappingId}/revoke', [$settlementController, 'revokeAccountMapping'])->whereNumber('mappingId')->middleware('auth.permission:finance.governance_settlement.configure')->name('governance-settlement.account-mappings.revoke');
Route::get('/governance-settlement/dividend-payables', [$settlementController, 'dividendPayables'])->middleware('auth.permission:finance.entity.view')->name('governance-settlement.dividend-payables.index');
Route::post('/governance-settlement/dividend-payables', [$settlementController, 'createDividendPayable'])->middleware('auth.permission:finance.governance_settlement.configure')->name('governance-settlement.dividend-payables.store');
Route::post('/governance-settlement/dividend-payables/{payableId}/approve', [$settlementController, 'approveDividendPayable'])->whereNumber('payableId')->middleware('auth.permission:finance.governance_settlement.approve')->name('governance-settlement.dividend-payables.approve');
Route::post('/governance-settlement/settlements/{settlementId}/cash', [$settlementController, 'executeCash'])->whereNumber('settlementId')->middleware('auth.permission:finance.governance_settlement.execute')->name('governance-settlement.settlements.cash');
Route::post('/governance-settlement/settlements/{settlementId}/dividend-offset', [$settlementController, 'executeDividendOffset'])->whereNumber('settlementId')->middleware('auth.permission:finance.governance_settlement.execute')->name('governance-settlement.settlements.dividend-offset');
Route::get('/governance-settlement/reconciliation', [$settlementController, 'reconciliation'])->middleware('auth.permission:finance.report.view')->name('governance-settlement.reconciliation');

$intelligenceController = \MaaleArna\Arna\Core\Domains\Finance\Http\Controllers\FinanceIntelligenceController::class;
Route::get('/intelligence/evidence', [$intelligenceController, 'evidence'])->middleware('auth.permission:finance.ai.view')->name('intelligence.evidence');
Route::get('/intelligence/proposals', [$intelligenceController, 'proposals'])->middleware('auth.permission:finance.ai.view')->name('intelligence.proposals.index');
Route::post('/intelligence/proposals', [$intelligenceController, 'generate'])->middleware('auth.permission:finance.ai.propose')->name('intelligence.proposals.store');
Route::post('/intelligence/proposals/{proposalId}/approve', [$intelligenceController, 'approve'])->whereNumber('proposalId')->middleware('auth.permission:finance.ai.approve')->name('intelligence.proposals.approve');
Route::post('/intelligence/proposals/{proposalId}/reject', [$intelligenceController, 'reject'])->whereNumber('proposalId')->middleware('auth.permission:finance.ai.approve')->name('intelligence.proposals.reject');

$subledgerInboxController = \MaaleArna\Arna\Core\Domains\Finance\Http\Controllers\FinanceSubledgerInboxController::class;
Route::get('/subledger/inbox', [$subledgerInboxController, 'index'])->middleware('auth.permission:finance.subledger.view')->name('subledger.inbox.index');
Route::post('/subledger/inbox', [$subledgerInboxController, 'receive'])->middleware('auth.permission:finance.subledger.ingest')->name('subledger.inbox.receive');

$integrationHealthController = \MaaleArna\Arna\Core\Domains\Finance\Http\Controllers\FinanceIntegrationHealthController::class;
Route::get('/operations/integration-health', $integrationHealthController)->middleware('auth.permission:finance.integration.view')->name('operations.integration-health');

// Annual shareholder dividends, payments, tax remittance and reinvestment.
$dividendDistributionController = \MaaleArna\Arna\Core\Domains\Finance\Http\Controllers\AnnualDividendDistributionController::class;
Route::get('/dividend-distributions', [$dividendDistributionController, 'index'])->middleware('auth.permission:finance.entity.view')->name('dividend-distributions.index');
Route::post('/dividend-distributions', [$dividendDistributionController, 'store'])->middleware('auth.permission:finance.entity.manage')->name('dividend-distributions.store');
Route::get('/dividend-distributions/{distributionId}', [$dividendDistributionController, 'show'])->whereNumber('distributionId')->middleware('auth.permission:finance.entity.view')->name('dividend-distributions.show');
Route::post('/dividend-distributions/{distributionId}/certify-profit', [$dividendDistributionController, 'certifyProfit'])->whereNumber('distributionId')->middleware('auth.permission:finance.entity.manage')->name('dividend-distributions.certify-profit');
Route::get('/dividend-distributions/{distributionId}/share-class-weights', [$dividendDistributionController, 'shareClassWeights'])->whereNumber('distributionId')->middleware('auth.permission:finance.entity.view')->name('dividend-distributions.share-class-weights.index');
Route::post('/dividend-distributions/{distributionId}/share-class-weights', [$dividendDistributionController, 'requestShareClassWeight'])->whereNumber('distributionId')->middleware('auth.permission:finance.entity.manage')->name('dividend-distributions.share-class-weights.store');
Route::post('/dividend-distributions/{distributionId}/share-class-weights/{weightId}/approve', [$dividendDistributionController, 'approveShareClassWeight'])->whereNumber('distributionId')->whereNumber('weightId')->middleware('auth.permission:finance.entity.manage')->name('dividend-distributions.share-class-weights.approve');

Route::post('/dividend-distributions/{distributionId}/shareholders/{shareholderId}/tax-assessment', [$dividendDistributionController, 'assessRecipientTax'])->whereNumber('distributionId')->whereNumber('shareholderId')->middleware('auth.permission:finance.entity.manage')->name('dividend-distributions.tax-assessment');
Route::post('/dividend-distributions/{distributionId}/historical-entitlements', [$dividendDistributionController, 'recordHistoricalEntitlements'])->whereNumber('distributionId')->middleware('auth.permission:finance.entity.manage')->name('dividend-distributions.historical-entitlements.store');
Route::post('/dividend-distributions/{distributionId}/historical-entitlements/approve', [$dividendDistributionController, 'approveHistoricalEntitlements'])->whereNumber('distributionId')->middleware('auth.permission:finance.entity.manage')->name('dividend-distributions.historical-entitlements.approve');
$historicalDividendController = \MaaleArna\Arna\Core\Domains\Finance\Http\Controllers\HistoricalDividendLifecycleController::class;
Route::get('/dividend-distributions/{distributionId}/historical-entitlements/{itemId}/summary', [$historicalDividendController, 'summary'])->whereNumber('distributionId')->whereNumber('itemId')->middleware('auth.permission:finance.entity.view')->name('dividend-distributions.historical-entitlements.summary');
Route::get('/dividend-distributions/{distributionId}/historical-entitlements/{itemId}/payments', [$historicalDividendController, 'payments'])->whereNumber('distributionId')->whereNumber('itemId')->middleware('auth.permission:finance.entity.view')->name('dividend-distributions.historical-entitlements.payments.index');
Route::post('/dividend-distributions/{distributionId}/historical-entitlements/{itemId}/payments', [$historicalDividendController, 'recordPayment'])->whereNumber('distributionId')->whereNumber('itemId')->middleware('auth.permission:finance.entity.manage')->name('dividend-distributions.historical-entitlements.payments.store');
Route::post('/historical-dividend-payments/{paymentId}/approve', [$historicalDividendController, 'approvePayment'])->whereNumber('paymentId')->middleware('auth.permission:finance.entity.manage')->name('historical-dividend-payments.approve');
Route::post('/historical-dividend-payments/{paymentId}/reject', [$historicalDividendController, 'rejectPayment'])->whereNumber('paymentId')->middleware('auth.permission:finance.entity.manage')->name('historical-dividend-payments.reject');
Route::get('/dividend-distributions/{distributionId}/historical-entitlements/{itemId}/adjustments', [$historicalDividendController, 'adjustments'])->whereNumber('distributionId')->whereNumber('itemId')->middleware('auth.permission:finance.entity.view')->name('dividend-distributions.historical-entitlements.adjustments.index');
Route::post('/dividend-distributions/{distributionId}/historical-entitlements/{itemId}/adjustments', [$historicalDividendController, 'recordAdjustment'])->whereNumber('distributionId')->whereNumber('itemId')->middleware('auth.permission:finance.entity.manage')->name('dividend-distributions.historical-entitlements.adjustments.store');
Route::post('/historical-dividend-adjustments/{adjustmentId}/approve', [$historicalDividendController, 'approveAdjustment'])->whereNumber('adjustmentId')->middleware('auth.permission:finance.entity.manage')->name('historical-dividend-adjustments.approve');
Route::post('/historical-dividend-adjustments/{adjustmentId}/reject', [$historicalDividendController, 'rejectAdjustment'])->whereNumber('adjustmentId')->middleware('auth.permission:finance.entity.manage')->name('historical-dividend-adjustments.reject');
Route::post('/dividend-distributions/{distributionId}/calculate', [$dividendDistributionController, 'calculate'])->whereNumber('distributionId')->middleware('auth.permission:finance.entity.manage')->name('dividend-distributions.calculate');
Route::post('/dividend-distributions/{distributionId}/approve', [$dividendDistributionController, 'approve'])->whereNumber('distributionId')->middleware('auth.permission:finance.entity.manage')->name('dividend-distributions.approve');
Route::post('/dividend-distributions/{distributionId}/cancel', [$dividendDistributionController, 'cancel'])->whereNumber('distributionId')->middleware('auth.permission:finance.entity.manage')->name('dividend-distributions.cancel');
$dividendPaymentController = \MaaleArna\Arna\Core\Domains\Finance\Http\Controllers\DividendPaymentController::class;
Route::get('/dividend-wallet-settlements', [$dividendPaymentController, 'walletSettlements'])->middleware('auth.permission:finance.entity.view')->name('dividend-wallet-settlements.index');
Route::post('/dividend-wallet-settlements/payables/{payableId}/settle', [$dividendPaymentController, 'settleToWallet'])->whereNumber('payableId')->middleware('auth.permission:finance.journal.post')->name('dividend-wallet-settlements.store');
Route::post('/dividend-wallet-settlements/{settlementId}/reverse', [$dividendPaymentController, 'reverseWalletSettlement'])->whereNumber('settlementId')->middleware('auth.permission:finance.journal.reverse')->name('dividend-wallet-settlements.reverse');
Route::get('/dividend-payment-batches', [$dividendPaymentController, 'index'])->middleware('auth.permission:finance.entity.view')->name('dividend-payment-batches.index');
Route::post('/dividend-payment-batches', [$dividendPaymentController, 'store'])->middleware('auth.permission:finance.entity.manage')->name('dividend-payment-batches.store');
Route::post('/dividend-payment-batches/{batchId}/approve', [$dividendPaymentController, 'approve'])->whereNumber('batchId')->middleware('auth.permission:finance.entity.manage')->name('dividend-payment-batches.approve');
Route::post('/dividend-payment-batches/{batchId}/cancel', [$dividendPaymentController, 'cancel'])->whereNumber('batchId')->middleware('auth.permission:finance.entity.manage')->name('dividend-payment-batches.cancel');
Route::post('/dividend-payment-batches/{batchId}/items/{itemId}/confirm', [$dividendPaymentController, 'confirm'])->whereNumber('batchId')->whereNumber('itemId')->middleware('auth.permission:finance.journal.post')->name('dividend-payment-batches.items.confirm');
Route::post('/dividend-payment-batches/{batchId}/items/{itemId}/fail', [$dividendPaymentController, 'fail'])->whereNumber('batchId')->whereNumber('itemId')->middleware('auth.permission:finance.journal.post')->name('dividend-payment-batches.items.fail');
Route::post('/dividend-payment-batches/{batchId}/reconcile', [$dividendPaymentController, 'reconcile'])->whereNumber('batchId')->middleware('auth.permission:finance.report.view')->name('dividend-payment-batches.reconcile');
$dividendTaxRemittanceController = \MaaleArna\Arna\Core\Domains\Finance\Http\Controllers\DividendTaxRemittanceController::class;
Route::get('/dividend-tax-remittances', [$dividendTaxRemittanceController, 'index'])->middleware('auth.permission:finance.entity.view')->name('dividend-tax-remittances.index');
Route::post('/dividend-tax-remittances', [$dividendTaxRemittanceController, 'store'])->middleware('auth.permission:finance.entity.manage')->name('dividend-tax-remittances.store');
Route::post('/dividend-tax-remittances/{remittanceId}/approve', [$dividendTaxRemittanceController, 'approve'])->whereNumber('remittanceId')->middleware('auth.permission:finance.entity.manage')->name('dividend-tax-remittances.approve');
Route::post('/dividend-tax-remittances/{remittanceId}/cancel', [$dividendTaxRemittanceController, 'cancel'])->whereNumber('remittanceId')->middleware('auth.permission:finance.entity.manage')->name('dividend-tax-remittances.cancel');
Route::post('/dividend-tax-remittances/{remittanceId}/confirm', [$dividendTaxRemittanceController, 'confirm'])->whereNumber('remittanceId')->middleware('auth.permission:finance.journal.post')->name('dividend-tax-remittances.confirm');

Route::get('/dividend-reinvestments', [$dividendDistributionController, 'reinvestments'])->middleware('auth.permission:finance.entity.view')->name('dividend-reinvestments.index');
Route::post('/dividend-share-subscription-balances', [$dividendDistributionController, 'recordShareSubscriptionBalance'])->middleware('auth.permission:finance.entity.manage')->name('dividend-share-subscription-balances.store');
Route::post('/dividend-reinvestments', [$dividendDistributionController, 'recordReinvestment'])->middleware('auth.permission:finance.entity.manage')->name('dividend-reinvestments.store');
Route::post('/dividend-reinvestments/{reinvestmentId}/approve', [$dividendDistributionController, 'approveReinvestment'])->whereNumber('reinvestmentId')->middleware('auth.permission:finance.entity.manage')->name('dividend-reinvestments.approve');
Route::post('/dividend-reinvestments/{reinvestmentId}/post', [$dividendDistributionController, 'postReinvestment'])->whereNumber('reinvestmentId')->middleware('auth.permission:finance.journal.post')->name('dividend-reinvestments.post');
Route::post('/dividend-reinvestments/{reinvestmentId}/settle-seller', [$dividendDistributionController, 'settleReinvestmentSeller'])->whereNumber('reinvestmentId')->middleware('auth.permission:finance.journal.post')->name('dividend-reinvestments.settle-seller');
