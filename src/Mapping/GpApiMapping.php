<?php

namespace GlobalPayments\Api\Mapping;

use DateTime;
use Exception;
use GlobalPayments\Api\Entities\{
    Action,
    Terms,
    Address,
    AddressCollection,
    AlternativePaymentResponse,
    BankPaymentResponse,
    BatchSummary,
    BatchTotals,
    BNPLResponse,
    Card,
    CardIssuerResponse,
    Customer,
    DisputeDocument,
    DccRateData,
    Document,
    FileList,
    FileProcessor,
    FileUploaded,
    FraudManagementResponse,
    FraudRule,
    Payer,
    PayerDetails,
    PayByLinkResponse,
    PaymentMethodList,
    Person,
    PersonList,
    PhoneNumber,
    RecurringEntity,
    RiskAssessment,
    InstallmentData,
    ThirdPartyResponse,
    ThreeDSecure,
    Transaction,
    TransferFundsAccountCollection,
    FundsAccountDetails,
    User,
    UserAccount,
    UserLinks,
    MessageExtension
};

use GlobalPayments\Api\Entities\Enums\{
    AddressType,
    AuthenticationSource,
    CaptureMode,
    FraudFilterResult,
    PaymentMethodName,
    PaymentMethodType,
    PaymentProvider,
    PhoneNumberType,
    ReportType,
    Secure3dStatus,
    Secure3dVersion,
    TransactionStatus,
    UserType,
    AlternativePaymentType
};
use GlobalPayments\Api\Entities\Exceptions\{
    ApiException,
    ArgumentException,
    UnsupportedTransactionException
};
use GlobalPayments\Api\Entities\Reporting\{
    ActionSummary,
    DepositSummary,
    DisputeSummary,
    MerchantAccountSummary,
    MerchantSummary,
    PayByLinkSummary,
    StoredPaymentMethodSummary,
    TransactionSummary
};
use GlobalPayments\Api\PaymentMethods\{
    CreditCardData,
    ECheck,
    Installment,
    Bank
};
use GlobalPayments\Api\Utils\StringUtils;
use GlobalPayments\Api\Entities\GpApi\PagedResult;
use GlobalPayments\Api\Entities\GpApi\DTO\PaymentMethod;

class GpApiMapping
{
    const DCC_RESPONSE = 'RATE_LOOKUP';
    const LINK_CREATE = "LINK_CREATE";
    const LINK_EDIT = "LINK_EDIT";
    const TRN_INITIATE = "INITIATE";
    const MERCHANT_CREATE = 'MERCHANT_CREATE';
    const MERCHANT_LIST = 'MERCHANT_LIST';
    const MERCHANT_SINGLE = 'MERCHANT_SINGLE';
    const MERCHANT_EDIT = 'MERCHANT_EDIT';
    const MERCHANT_EDIT_INITIATED = 'MERCHANT_EDIT_INITIATED';
    const ADDRESS_LOOKUP = 'ADDRESS_LIST';
    const TRANSFER = 'TRANSFER';
    const FUNDS = 'FUNDS';
    const DOCUMENT_UPLOAD = 'DOCUMENT_UPLOAD';
    const FILE_CREATE = 'FILE_CREATE';
    const FILE_SINGLE = 'FILE_SINGLE';

    const BATCH_CLOSE = 'CLOSE';

    /** @var InstallmentData */
     public $installment;
    /**
     * Map a response to a Transaction object for further chaining
     *
     * @param Object $response
     * @return Transaction
     * @throws Exception
     */
    public static function mapResponse(object $response): Transaction
    {
        $transaction = new Transaction();

        if (empty($response)) {
            return $transaction;
        }

        // /decrypt responses do not contain an action object.
        if (empty($response->action) && self::isDecryptActionResponse($response)) {
            return self::mapDecryptResponse($response, $transaction);
        }

        $authorizationMode = !empty($response->authorization_mode)
            ? strtoupper((string) $response->authorization_mode)
            : null;
        $authorizationModeResult = !empty($response->authorization_mode_result)
            ? strtoupper((string) $response->authorization_mode_result)
            : null;

        $transaction->authorizationMode = $authorizationMode;
        $transaction->authorizationModeResult = $authorizationModeResult;

        $rawResultCode = $response->action->result_code
            ?? $response->result_code
            ?? $response->response_code
            ?? null;

        $normalizedRawResultCode = self::normalizeResponseCode(
            $rawResultCode !== null ? (string) $rawResultCode : null,
            $response->status ?? null
        );

        if ($authorizationModeResult === 'PARTIAL' && in_array($normalizedRawResultCode, ['00', '10'], true)) {
            $rawResultCode = $authorizationModeResult;
        }

        $transaction->responseCode = self::normalizeResponseCode(
            $rawResultCode !== null ? (string) $rawResultCode : null,
            $response->status ?? null
        );
        $transaction->responseMessage = $response->status;

        switch ($response->action->type) {
            case self::TRANSFER:
                $transaction->paymentMethodType = PaymentMethodType::ACCOUNT_FUNDS;
                break;
            case self::LINK_CREATE:
            case self::LINK_EDIT:
                $transaction->payByLinkResponse = self::mapPayByLinkResponse($response);
                if (!empty($response->transactions)) {
                    $trn = $response->transactions;
                    $transaction->balanceAmount = isset($trn->amount) ?
                        StringUtils::toAmount($trn->amount, $trn->currency ?? null) : null;
                    if (isset($trn->allowed_payment_methods)) {
                        $transaction->payByLinkResponse->allowedPaymentMethods = $trn->allowed_payment_methods;
                    }
                }

                return $transaction;
        }

        $transaction->transactionId = $response->id;
        if (self::isDecryptActionResponse($response)) {
            $transaction->decryptId = $response->id;
        }
        $transaction->action = self::mapActionMetadata($response->action ?? null);
        $transaction->transactionType = $response->type ?? null;
        $transaction->type = $response->type ?? null;
        $transaction->channel = $response->channel ?? null;
        $transaction->amount = isset($response->amount) && $response->amount !== '' ?
            StringUtils::toAmount($response->amount, $response->currency ?? null) : null;
        $transaction->currency = $response->currency ?? null;
        $transaction->country = $response->country ?? null;
        $transaction->accountName = $response->account_name ?? null;
        $transaction->clientTransactionId = !empty($response->reference) ? $response->reference : null;
        $transaction->timestamp = !empty($response->time_created) ? $response->time_created : '';
        $transaction->referenceNumber = !empty($response->reference) ? $response->reference : null;
        $transaction->originalTransactionType = $response->type ?? $response->transaction_type ?? null;
        $transaction->merchantId = $response->merchant_id ?? null;
        $transaction->merchantName = $response->merchant_name ?? null;
        $transaction->accountId = $response->account_id ?? null;
        $transaction->accountName = $response->account_name ?? null;
        $transaction->country = $response->country ?? null;
        $transaction->channel = $response->channel ?? null;
        $batchSummary = new BatchSummary();
        $batchSummary->batchReference = !empty($response->batch_id) ? $response->batch_id : null;
        $batchSummary->transactionCount = !empty($response->transaction_count) ? $response->transaction_count : null;
        if ($response->action->type == self::BATCH_CLOSE) {
            self::mapBatchCloseResponse($batchSummary, $response);
        }
        $transaction->batchSummary = $batchSummary;
        $transaction->balanceAmount = (isset($response->amount) && $response->amount !== '') ?
            StringUtils::toAmount($response->amount, $response->currency ?? null) : null;
        $transaction->authorizedAmount = ($response->status == TransactionStatus::PREAUTHORIZED && isset($response->amount) && $response->amount !== '') ?
            StringUtils::toAmount($response->amount, $response->currency ?? null) : null;
        $transaction->multiCapture = (!empty($response->capture_mode) && $response->capture_mode == CaptureMode::MULTIPLE);
        $transaction->fingerprint = !empty($response->fingerprint) ? $response->fingerprint : null;
        $transaction->fingerprintIndicator = !empty($response->fingerprint_presence_indicator) ?
            $response->fingerprint_presence_indicator : null;

        if (isset($response->payment_method->bnpl)) {
            return self::mapBNPLResponse($response, $transaction);
        }

        $transaction->token = substr($response->id, 0, 4) === PaymentMethod::PAYMENT_METHOD_TOKEN_PREFIX ?
            $response->id : null;
        $transaction->tokenUsageMode = !empty($response->usage_mode) ? $response->usage_mode : null;
        if (!empty($response->payment_method)) {
            self::mapAndApplyPaymentMethodDetails($transaction, $response->payment_method);
        }
        if (!empty($response->transfers)) {
            self::mapTransferFundsAccountDetails($transaction, $response->transfers);
        }

        if (!empty($response->card)) {
            $transaction->cardDetails = self::mapCardDetails($response->card);

            $transaction->cardNumber = !empty($response->card->number) ? $response->card->number : null;
            $transaction->cardType = !empty($response->card->brand) ? $response->card->brand : '';
            $transaction->cardExpMonth = $response->card->expiry_month ?? null;
            $transaction->cardExpYear = $response->card->expiry_year ?? null;
            $transaction->cvnResponseCode = !empty($response->card->cvv) ? $response->card->cvv : null;
            $transaction->cardBrandTransactionId = !empty($response->card->brand_reference) ?
                $response->card->brand_reference : null;
        }

        // Look for CVV result elsewhere if missing $transaction->cvnResponseCode
        if (
            empty($transaction->cvnResponseCode) &&
            !empty($transaction->cardIssuerResponse) &&
            !empty($transaction->cardIssuerResponse->cvvResult)
        ) {
            $transaction->cvnResponseCode = $transaction->cardIssuerResponse->cvvResult;
        }

        // Look for AVS result elsewhere if missing $transaction->avsResponseCode
        if (
            (empty($transaction->avsResponseCode) || (strlen($transaction->avsResponseCode) > 1)) &&
            !empty($transaction->cardIssuerResponse) &&
            !empty($transaction->cardIssuerResponse->avsAddressResult)
        ) {
            $transaction->avsResponseCode = $transaction->cardIssuerResponse->avsAddressResult;
        }

        $dccDataResponse = $response->action->type === self::DCC_RESPONSE ? $response : ($response->currency_conversion ?? null);
        if (!empty($dccDataResponse)) {
            $transaction->dccRateData = self::mapDccInfo($dccDataResponse);
        }
        $transaction->multiCapture = (!empty($response->capture_mode) && $response->capture_mode == CaptureMode::MULTIPLE);
        $transaction->fraudFilterResponse = !empty($response->risk_assessment) ?
            self::mapFraudManagement(reset($response->risk_assessment)) : null;
        if (!empty($response->payer)) {
            $transaction->payerDetails = self::mapPayerDetails($response->payer);
        }

        if (!empty($response->installment)) {
            $transaction->installment = $response->installment;
        }
    
        return $transaction;
    }

    private static function mapDecryptResponse(object $response, Transaction $transaction): Transaction
    {
        $transaction->transactionId = $response->id ?? null;
        $transaction->decryptId = $response->id ?? null;
        $rawResultCode = $response->result ?? ($response->result_code ?? null);
        $transaction->responseCode = self::normalizeResponseCode(
            $rawResultCode !== null ? (string) $rawResultCode : null,
            $response->status ?? null
        );
        $transaction->responseMessage = $response->status ?? null;

        if (!empty($response->payment_method)) {
            self::mapAndApplyPaymentMethodDetails($transaction, $response->payment_method);
        }

        if (!empty($response->payer)) {
            $transaction->payerDetails = self::mapPayerDetails($response->payer);
        }

        return $transaction;
    }

    private static function normalizeResponseCode(?string $responseCode, ?string $status = null): ?string
    {
        $normalizedResponseCode = $responseCode !== null ? strtoupper(trim((string) $responseCode)) : null;
        $normalizedStatus = ($normalizedResponseCode === null || $normalizedResponseCode === '') && $status !== null
            ? strtoupper(trim($status))
            : null;

        foreach ([$normalizedResponseCode, $normalizedStatus] as $value) {
            if ($value === null || $value === '') {
                continue;
            }

            if (in_array($value, ['00', '10'], true)) {
                return $value;
            }

            if (in_array($value, ['0', '000'], true)) {
                return '00';
            }

            if (in_array($value, ['1', '010'], true)) {
                return '10';
            }

            if (in_array($value, [
                TransactionStatus::CAPTURED,
                TransactionStatus::PREAUTHORIZED,
                TransactionStatus::INITIATED,
                TransactionStatus::REVERSED,
                TransactionStatus::BATCHED,
                TransactionStatus::FUNDED,
                'SUCCESS',
                'APPROVED',
                'APPROVAL',
                'AUTHORIZED',
                'AUTHORISED',
                'CAPTURED',
                'PREAUTHORISED',
                'INITIATED',
                'REVERSED',
                'BATCHED',
                'FUNDED',
            ], true)) {
                return '00';
            }

            if (in_array($value, [
                'PARTIAL_APPROVAL',
                'PARTIALLY_APPROVED',
                'PARTIAL_CAPTURED',
                'PARTIALLY_CAPTURED',
                'PARTIAL',
            ], true)) {
                return '10';
            }
        }

        return $normalizedResponseCode ?? $normalizedStatus ?? $responseCode;
    }
    private static function mapBatchCloseResponse(BatchSummary &$batchSummary, $response): void
    {
        $batchSummary->id = $response->id;
        $batchSummary->processedDeviceId = $response->device_reference ?? null;
        $batchSummary->totalAmount = !empty($response->amount) ?
            StringUtils::toAmount($response->amount, $response->currency ?? null) : null;
        $batchSummary->hostTotalCnt = $response->host_breakdown->count ?? null;
        $batchSummary->hostTotalAmt = !empty($response->host_breakdown->amount) ?
            StringUtils::toAmount($response->host_breakdown->amount, $response->currency ?? null) : null;
        $batchSummary->batchTotals = self::extractBatchTotals($response);
        $batchSummary->brandBreakdown = [];
        if (!empty($response->brand_breakdown) && is_iterable($response->brand_breakdown)) {
            foreach ($response->brand_breakdown as $brandBreakdown) {
                $batchSummary->brandBreakdown[$brandBreakdown->brand] = self::extractBatchTotals($brandBreakdown);
            }
        }
    }

    private static function extractBatchTotals($response): BatchTotals
    {
        $batchTotals = new BatchTotals();
        $batchTotals->salesCount = $response->sales->count ?? null;
        $batchTotals->saleAmount = !empty($response->sales->amount) ?
            StringUtils::toAmount($response->sales->amount, $response->currency ?? null) : null;
        $batchTotals->refundsCount = $response->refunds->count ?? null;
        $batchTotals->refundsAmount = !empty($response->refunds->amount) ?
            StringUtils::toAmount($response->refunds->amount, $response->currency ?? null) : null;
        $batchTotals->fundingCreditCount = $response->funding_credit->count ?? null;
        $batchTotals->fundingCreditAmount = !empty($response->funding_credit->amount) ?
            StringUtils::toAmount($response->funding_credit->amount, $response->currency ?? null) : null;
        $batchTotals->fundingDebitCount = $response->funding_debit->count ?? null;
        $batchTotals->fundingDebitAmount = !empty($response->funding_debit->amount) ?
            StringUtils::toAmount($response->funding_debit->amount, $response->currency ?? null) : null;
        $batchTotals->totalGratuityAmt = !empty($response->gratuity_amount) ?
            StringUtils::toAmount($response->gratuity_amount, $response->currency ?? null) : null;
        $batchTotals->totalAmount = (isset($response->amount) && $response->amount !== '') ?
            StringUtils::toAmount($response->amount, $response->currency ?? null) : null;
        $batchTotals->totalCount = $response->count ?? null;

        return $batchTotals;
    }

    /**
     * @throws Exception
     */
    private static function mapTransferFundsAccountDetails(&$transaction, $transfersResponse): void
    {
        $transfers = new TransferFundsAccountCollection();
        foreach ($transfersResponse as $transferResponse) {
            $transfer = new FundsAccountDetails();
            $transfer->id = $transferResponse->id;
            $transfer->timeCreated = !empty($transferResponse->time_created) ?
                new DateTime($transferResponse->time_created) : '';
            $transfer->amount = !empty($transferResponse->amount) ?
                StringUtils::toAmount($transferResponse->amount, $transferResponse->currency ?? null) : null;
            $transfer->reference = $transferResponse->reference ?? null;
            $transfer->description = $transferResponse->description ?? null;
            $transfer->status = $transferResponse->status ?? null;
            $transfers->add($transfer, $transferResponse->id);
        }
        $transaction->transfersFundsAccount = $transfers;
    }

    private static function mapPaymentMethodTransactionDetails(Transaction &$transaction, $paymentMethodResponse): void
    {
        $paymentMethodResponse = self::normalizeToObject($paymentMethodResponse);

        $cardIssuerResponse = new CardIssuerResponse();
        $cardIssuerResponse->result = $paymentMethodResponse->result ?? null;
        if (!empty($paymentMethodResponse->id)) {
            $transaction->token = $paymentMethodResponse->id;
        }
        $transaction->fingerprint = !empty($paymentMethodResponse->fingerprint) ?
            $paymentMethodResponse->fingerprint : null;
        $transaction->fingerprintIndicator = !empty($paymentMethodResponse->fingerprint_presence_indicator) ?
            $paymentMethodResponse->fingerprint_presence_indicator : null;
        $paymentMethodObj = $paymentMethodResponse->card ?? ($paymentMethodResponse->digital_wallet ?? null);
        if (!empty($paymentMethodObj)) {
            $transaction->cardDetails = self::mapCardDetails($paymentMethodObj);
            $transaction->entryMode = $paymentMethodResponse->entry_mode ?? $transaction->cardDetails->entryMode ?? null;
            $transaction->cardDetails->entryMode = $transaction->entryMode;
            if (!empty($paymentMethodResponse->encryption)) {
                $transaction->cardDetails->encryption = is_object($paymentMethodResponse->encryption)
                    ? $paymentMethodResponse->encryption
                    : (object) $paymentMethodResponse->encryption;
            }

            $transaction->cardLast4 = $paymentMethodObj->masked_number_last4 ?? null;
            $transaction->cardType = $paymentMethodObj->brand ?? null;
            $transaction->cvnResponseCode = $paymentMethodObj->cvv ?? null;
            $transaction->cvnResponseMessage = $paymentMethodObj->cvv_result ?? null;
            $transaction->cardBrandTransactionId = $paymentMethodObj->brand_reference ?? null;
            $transaction->avsResponseCode = $paymentMethodObj->avs_postal_code_result ?? null;
            $transaction->avsAddressResponse = $paymentMethodObj->avs_address_result ?? null;
            $transaction->avsResponseMessage = $paymentMethodObj->avs_action ?? null;
            $transaction->authorizationCode = $paymentMethodObj->authcode ?? null;
            if (!empty($paymentMethodObj->provider)) {
                self::mapCardIssuerResponse($cardIssuerResponse, $paymentMethodObj->provider);
            }
        }

        $transaction->cardIssuerResponse = $cardIssuerResponse;
        if (
            !empty($paymentMethodResponse->apm) &&
            is_string($paymentMethodResponse->apm->provider) &&
            $paymentMethodResponse->apm->provider == strtolower(PaymentProvider::OPEN_BANKING)
        ) {
            $transaction->paymentMethodType = PaymentMethodType::BANK_PAYMENT;
            $obResponse = new BankPaymentResponse();
            $obResponse->redirectUrl = self::normalizeRedirectUrl(
                is_string($paymentMethodResponse->redirect_url ?? null) ? $paymentMethodResponse->redirect_url : null
            );
            $obResponse->paymentStatus = $paymentMethodResponse->message ?? null;
            $obResponse->accountNumber = $paymentMethodResponse->bank_transfer->account_number ?? null;
            $obResponse->sortCode = $paymentMethodResponse->bank_transfer->bank->code ?? null;
            $obResponse->accountName = $paymentMethodResponse->bank_transfer->bank->name ?? null;
            $obResponse->iban = $paymentMethodResponse->bank_transfer->iban ?? null;
            $transaction->accountNumberLast4 = $paymentMethodResponse->bank_transfer->masked_account_number_last4 ?? null;
            $transaction->bankPaymentResponse = $obResponse;
        } elseif (!empty($paymentMethodResponse->bank_transfer)) {
            $bankTransfer = $paymentMethodResponse->bank_transfer;
            $transaction->accountNumberLast4 = !empty($bankTransfer->masked_account_number_last4) ?
                $bankTransfer->masked_account_number_last4 : null;
            $transaction->accountType = !empty($bankTransfer->account_type) ? $bankTransfer->account_type : null;
            $transaction->paymentMethodType = PaymentMethodType::ACH;
        } elseif (!empty($paymentMethodResponse->apm)) {
            $transaction->paymentMethodType = PaymentMethodType::APM;
        }

        if (
            !empty($paymentMethodResponse->apm) &&
            !empty($paymentMethodResponse->apm->provider) &&
            is_string($paymentMethodResponse->apm->provider) &&
            strcasecmp(
                $paymentMethodResponse->apm->provider,
                strtolower(AlternativePaymentType::BLIK)
            ) === 0
        ) {
            $alternativePaymentResponse = new AlternativePaymentResponse();
            $alternativePaymentResponse->redirectUrl = self::normalizeRedirectUrl(
                is_string($paymentMethodResponse->apm->redirect_url ?? null)
                    ? $paymentMethodResponse->apm->redirect_url
                    : null
            );
            $alternativePaymentResponse->providerName = $paymentMethodResponse->apm->provider ?? null;
            $transaction->alternativePaymentResponse = $alternativePaymentResponse;
        }

        if (
            !empty($paymentMethodResponse->apm) &&
            !empty($paymentMethodResponse->apm->provider) &&
            is_string($paymentMethodResponse->apm->provider) &&
            strcasecmp($paymentMethodResponse->apm->provider, "BANK_PAYMENT") === 0
        ) {
            $alternativePaymentResponse = new AlternativePaymentResponse();
            $alternativePaymentResponse->providerName = !empty($paymentMethodResponse->apm->provider);
            $transaction->alternativePaymentResponse = $alternativePaymentResponse;

            if(!empty($paymentMethodResponse->apm->bank)) {
                $bank = $paymentMethodResponse->apm->bank;

                $obResponse = new Bank();
                $obResponse->name = $bank->name;
                $obResponse->identifierCode = $bank->identifier_code;
                $obResponse->iban = $bank->iban;
                $obResponse->code = $bank->code;
                $obResponse->accountNumber = $bank->account_number;
                $transaction->bankPaymentResponse = $obResponse;
            }
        }

        if (
            !empty($paymentMethodResponse->shipping_address) ||
            !empty($paymentMethodResponse->payer)
        ) {
            $transaction->payerDetails = self::mapPayerDetails($paymentMethodResponse->payer, $paymentMethodResponse->shipping_address);
        }
    }

    private static function isDecryptActionResponse(object $response): bool
    {
        return (
            ($response->type ?? null) === 'DECRYPT' ||
            (!empty($response->action) && ($response->action->type ?? null) === 'DECRYPT_TOKEN')
        );
    }

    private static function mapAndApplyPaymentMethodDetails(
        Transaction &$transaction,
        array|object|null $paymentMethodResponse
    ): void
    {
        self::mapPaymentMethodTransactionDetails($transaction, $paymentMethodResponse);
        self::applyPaymentMethodToken($transaction, $paymentMethodResponse);
    }

    private static function applyPaymentMethodToken(
        Transaction &$transaction,
        array|object|null $paymentMethodResponse
    ): void
    {
        $paymentMethodId = self::extractPaymentMethodId($paymentMethodResponse);
        if (empty($transaction->token) && !empty($paymentMethodId)) {
            $transaction->token = $paymentMethodId;
        }
    }

    private static function extractPaymentMethodId(array|object|null $paymentMethodResponse): ?string
    {
        if (is_array($paymentMethodResponse)) {
            return $paymentMethodResponse['id'] ?? null;
        }

        if (is_object($paymentMethodResponse)) {
            return $paymentMethodResponse->id ?? null;
        }

        return null;
    }

    private static function normalizeToObject(mixed $value): object
    {
        if (is_object($value)) {
            return $value;
        }

        if (is_array($value)) {
            $decoded = json_decode(json_encode($value));

            if (is_object($decoded)) {
                return $decoded;
            }

            return (object) ($decoded ?? []);
        }

        return new \stdClass();
    }

    private static function mapPayerDetails($payer, $shippingAddress = null): PayerDetails
    {
        $payerDetails = new PayerDetails();
        $payerDetails->id = $payer->id ?? null;
        $payerDetails->email = $payer->email ?? null;
        $payerDetails->reference = $payer->reference ?? null;

        if (!empty($payer->billing_address)) {
            $billingAddress = $payer->billing_address;
            $payerDetails->firstName = $billingAddress->first_name ?? null;
            $payerDetails->lastName = $billingAddress->last_name ?? null;
            $payerDetails->billingAddress = self::mapAddressObject(
                $billingAddress,
                AddressType::BILLING
            );
        }
        $payerDetails->shippingAddress = self::mapAddressObject($shippingAddress, AddressType::SHIPPING);

        return $payerDetails;
    }

    private static function mapFraudManagement($fraudResponse): FraudManagementResponse
    {
        $fraudFilterResponse = new FraudManagementResponse();
        $fraudFilterResponse->fraudResponseMode = $fraudResponse->mode ?? null;
        $fraudFilterResponse->fraudResponseResult = !empty($fraudResponse->result) ?
            self::mapFraudResponseResult($fraudResponse->result) : '';
        $fraudFilterResponse->fraudResponseMessage = $fraudResponse->message ?? null;
        if (!empty($fraudResponse->rules)) {
            foreach ($fraudResponse->rules as $rule) {
                $fraudRule = new FraudRule();
                $fraudRule->key = $rule->reference ?? null;
                $fraudRule->mode = $rule->mode ?? null;
                $fraudRule->description = $rule->description ?? null;
                $fraudRule->result = !empty($rule->result) ? self::mapFraudResponseResult($rule->result) : null;
                $fraudFilterResponse->fraudResponseRules[] = $fraudRule;
            }
        }

        return $fraudFilterResponse;
    }

    private static function mapFraudResponseResult($fraudResponseResult): string
    {
        switch ($fraudResponseResult) {
            case 'PENDING_REVIEW':
                return FraudFilterResult::HOLD;
            case 'ACCEPTED':
                return FraudFilterResult::PASS;
            case 'REJECTED':
                return FraudFilterResult::BLOCK;
            case 'NOT_EXECUTED':
                return FraudFilterResult::NOT_EXECUTED;
            case 'RELEASE_SUCCESSFUL':
                return FraudFilterResult::RELEASE_SUCCESSFUL;
            case 'HOLD_SUCCESSFUL':
                return FraudFilterResult::HOLD_SUCCESSFUL;
            default:
                return 'UNKNOWN';
        }
    }

    private static function mapDccInfo($response): DccRateData
    {
        $dccRateData = new DccRateData();
        $dccRateData->dccId = $response->id ?? null;
        $dccRateData->model = $response->model ?? null;
        $dccRateData->status = $response->status ?? null;
        $dccRateData->country = $response->country ?? null;
        $dccRateData->channel = $response->channel ?? null;
        $dccRateData->transactionType = $response->transaction_type ?? null;
        $dccRateData->cardHolderCurrency = $response->payer_currency ?? null;
        $dccRateData->cardHolderAmount = isset($response->payer_amount) && $response->payer_amount !== '' ?
            StringUtils::toAmount($response->payer_amount, $response->payer_currency ?? null) : null;
        $dccRateData->minorUnits = $response->minor_units ?? null;
        $dccRateData->formattedAmount = $response->formatted_amount ?? null;
        $dccRateData->cardHolderRate = $response->exchange_rate ?? null;
        $dccRateData->merchantCurrency = $response->currency ?? null;
        $dccRateData->merchantAmount = isset($response->amount) && $response->amount !== '' ?
            StringUtils::toAmount($response->amount, $response->currency ?? null) : null;
        $dccRateData->marginRatePercentage = $response->margin_rate_percentage ?? null;
        $dccRateData->exchangeRateSourceName = $response->exchange_rate_source ?? null;
        $dccRateData->commissionPercentage = $response->commission_percentage ?? null;
        $dccRateData->exchangeRateSourceTimestamp = $response->exchange_rate_time_created ?? null;
        $dccRateData->merchantId = $response->merchant_id ?? null;
        $dccRateData->merchantName = $response->merchant_name ?? null;
        $dccRateData->accountId = $response->account_id ?? null;
        $dccRateData->accountName = $response->account_name ?? null;
        $dccRateData->reference = $response->reference ?? null;
        $dccRateData->action = self::mapActionMetadata($response->action ?? null);

        if (!empty($response->payment_method)) {
            $paymentMethod = self::normalizeToObject($response->payment_method);
            $dccRateData->paymentMethodResult = $paymentMethod->result ?? null;
            $dccRateData->paymentMethodMessage = $paymentMethod->message ?? null;
            $dccRateData->paymentMethodEntryMode = $paymentMethod->entry_mode ?? null;
            $dccRateData->paymentMethodName = $paymentMethod->name ?? null;

            if (!empty($paymentMethod->card)) {
                $dccRateData->cardDetails = self::mapCardDetails(self::normalizeToObject($paymentMethod->card));
            }
        }

        return $dccRateData;
    }

    /**
     * @param $response
     * @param $reportType
     * @return PayByLinkSummary|TransactionSummary|PagedResult|MerchantAccountSummary|DisputeSummary|ActionSummary|StoredPaymentMethodSummary|DepositSummary|DisputeDocument
     * @throws ApiException
     * @throws Exception
     */
    public static function mapReportResponse($response, $reportType): PayByLinkSummary|TransactionSummary|PagedResult|MerchantAccountSummary|DisputeSummary|ActionSummary|StoredPaymentMethodSummary|DepositSummary|DisputeDocument
    {
        switch ($reportType) {
            case ReportType::TRANSACTION_DETAIL:
                $report = self::mapTransactionSummary($response);
                break;
            case ReportType::FIND_TRANSACTIONS_PAGED:
            case ReportType::FIND_SETTLEMENT_TRANSACTIONS_PAGED:
                $report = self::setPagingInfo($response);
                foreach ($response->transactions as $transaction) {
                    $report->result[] = self::mapTransactionSummary($transaction);
                }
                break;
            case ReportType::DEPOSIT_DETAIL:
                $report = self::mapDepositSummary($response);
                break;
            case ReportType::FIND_DEPOSITS_PAGED:
                $report = self::setPagingInfo($response);
                foreach ($response->deposits as $deposit) {
                    $report->result[] = self::mapDepositSummary($deposit);
                }
                break;
            case ReportType::DOCUMENT_DISPUTE_DETAIL:
                $report = new DisputeDocument();
                $report->id = $response->id;
                $report->b64_content = $response->b64_content;
                break;
            case ReportType::DISPUTE_DETAIL:
            case ReportType::SETTLEMENT_DISPUTE_DETAIL:
                $report = self::mapDisputeSummary($response);
                break;
            case ReportType::FIND_DISPUTES_PAGED:
            case ReportType::FIND_SETTLEMENT_DISPUTES_PAGED:
                $report = self::setPagingInfo($response);
                foreach ($response->disputes as $dispute) {
                    $report->result[] = self::mapDisputeSummary($dispute);
                }
                break;
            case ReportType::FIND_STORED_PAYMENT_METHODS_PAGED:
                $report = self::setPagingInfo($response);
                foreach ($response->payment_methods as $spm) {
                    $report->result[] = self::mapStoredPaymentMethodSummary($spm);
                }
                break;
            case ReportType::STORED_PAYMENT_METHOD_DETAIL:
                $report = self::mapStoredPaymentMethodSummary($response);
                break;
            case ReportType::FIND_DCC_BIN_RANGES:
                $report = self::mapDccBinRangeSummary($response);
                break;
            case ReportType::ACTION_DETAIL:
                $report = self::mapActionsSummary($response);
                break;
            case ReportType::FIND_ACTIONS_PAGED:
                $report = self::setPagingInfo($response);
                foreach ($response->actions as $action) {
                    $report->result[] = self::mapActionsSummary($action);
                }
                break;
            case ReportType::PAYBYLINK_DETAIL:
                $report = self::mapPayByLinkSummary($response);
                break;
            case ReportType::FIND_PAYBYLINK_PAGED:
                $report = self::setPagingInfo($response);
                foreach ($response->links as $link) {
                    $report->result[] = self::mapPayByLinkSummary($link);
                }
                break;
            case ReportType::FIND_MERCHANTS_PAGED:
                $report = self::setPagingInfo($response);
                foreach ($response->merchants as $merchant) {
                    $report->result[] = self::mapMerchantSummary($merchant);
                }
                return $report;
            case ReportType::FIND_ACCOUNTS_PAGED:
                $report = self::setPagingInfo($response);
                foreach ($response->accounts as $account) {
                    $report->result[] = self::mapMerchantAccountSummary($account);
                }
                return $report;
            case ReportType::FIND_ACCOUNT_DETAIL:
                return self::mapMerchantAccountSummary($response);
            default:
                throw new ApiException("Report type not supported!");
        }

        return $report;
    }

    private static function mapDccBinRangeSummary(object $response): PagedResult
    {
        $summary = new PagedResult();
        $summary->timeCreated = $response->time_created ?? null;
        $summary->isLastPage = $response->is_last_page ?? null;
        $summary->timeRetrieved = $response->time_retrieved ?? null;
        $summary->currentIndex = isset($response->current_index) ? (int) $response->current_index : null;
        $summary->currentPageSize = isset($response->current_page_size) ? (int) $response->current_page_size : null;
        $summary->merchantId = $response->merchant_id ?? null;
        $summary->merchantName = $response->merchant_name ?? null;
        $summary->accountId = $response->account_id ?? null;
        $summary->accountName = $response->account_name ?? null;
        $summary->paging = isset($response->paging) ? self::normalizeToObject($response->paging) : null;
        $summary->action = self::mapActionMetadata($response->action ?? null);

        if (!empty($response->filter)) {
            $rawFilter = self::normalizeToObject($response->filter);
            $filter = new \stdClass();
            $filter->country = $rawFilter->country ?? null;
            $filter->merchantCurrency = $rawFilter->merchant_currency ?? null;
            $filter->payerCurrency = isset($rawFilter->payer_currency) ? array_values((array) $rawFilter->payer_currency) : null;
            $summary->filter = $filter;
        }

        foreach (($response->dcc_bin_ranges ?? []) as $rawRange) {
            $rangeData = self::normalizeToObject($rawRange);
            $summary->result[] = (object) [
                'lowPrefixNumber' => $rangeData->low_prefix_number ?? null,
                'highPrefixNumber' => $rangeData->high_prefix_number ?? null,
                'status' => $rangeData->status ?? null,
            ];
        }

        return $summary;
    }

    /**
     * Map the response from the search transaction request
     *
     * @param $response
     * @return TransactionSummary
     * @throws Exception
     */
    public static function mapTransactionSummary($response): TransactionSummary
    {
        $summary = self::createTransactionSummary($response);
        $summary->transactionLocalDate = !empty($response->time_created_reference) ?
            new DateTime($response->time_created_reference) : '';
        $summary->batchSequenceNumber = $response->batch_id;
        $summary->country = !empty($response->country) ? $response->country : null;
        $summary->originalTransactionId = !empty($response->parent_resource_id) ? $response->parent_resource_id : null;
        $summary->depositReference = !empty($response->deposit_id) ? $response->deposit_id : '';
        $summary->depositStatus = !empty($response->deposit_status) ? $response->deposit_status : '';
        $summary->depositTimeCreated = !empty($response->deposit_time_created) ?
            new DateTime($response->deposit_time_created) : '';
        $summary->settlementAmount = !empty($response->deposit_amount) ?
            StringUtils::toAmount($response->deposit_amount, $response->currency ?? null) : null;
        $summary->batchCloseDate = !empty($response->batch_time_created) ? new DateTime($response->batch_time_created) : '';
        $summary->orderId = $response->order->reference ?? null;

        if (isset($response->system)) {
            self::mapSystemResponse($summary, $response->system);
        }
        if (isset($response->payment_method)) {
            $paymentMethod = $response->payment_method;
            $summary->gatewayResponseCode = $paymentMethod->result ?? null;
            $summary->gatewayResponseMessage = $paymentMethod->message ?? null;
            $summary->entryMode = $paymentMethod->entry_mode ?? null;
            $summary->cardHolderName = $paymentMethod->name ?? '';
            $paymentMethodObj = null;

            /** map card details */
            if (isset($paymentMethod->card)) {
                $paymentMethodObj = $paymentMethod->card;
                $summary->aquirerReferenceNumber = $paymentMethodObj->arn ?? null;
                $summary->maskedCardNumber = $paymentMethodObj->masked_number_first6last4 ?? null;
                $summary->paymentType = PaymentMethodName::CARD;
                $summary->cardDetails = self::mapCardDetails($paymentMethodObj);
            }
            /** map digital wallet info */
            if (isset($paymentMethod->digital_wallet)) {
                $paymentMethodObj = $response->payment_method->digital_wallet;
                $summary->maskedPaymentToken = $paymentMethodObj->masked_token_first6last4 ?? null;
                $summary->paymentType = PaymentMethodName::DIGITAL_WALLET;
            }

            if (!empty($paymentMethodObj)) {
                $summary->cardType = $paymentMethodObj->brand ?? null;
                $summary->authCode = $paymentMethodObj->authcode ?? null;
                $summary->brandReference = $paymentMethodObj->brand_reference ?? null;
            }

            /** map ACH response info */
            if (
                isset($response->payment_method->bank_transfer) &&
                !isset($response->payment_method->apm)
            ) {
                $summary->paymentType = PaymentMethodName::BANK_TRANSFER;
                $bankTransfer = $response->payment_method->bank_transfer;
                $summary->accountNumberLast4 = !empty($bankTransfer->masked_account_number_last4) ?
                    $bankTransfer->masked_account_number_last4 : null;
                $summary->accountType = !empty($bankTransfer->account_type) ? $bankTransfer->account_type : null;
            }
            /** map APM response info */
            if (isset($response->payment_method->apm)) {
                /** map Open Banking response info */
                if (
                    is_string($response->payment_method->apm->provider) &&
                    $response->payment_method->apm->provider == strtolower(PaymentProvider::OPEN_BANKING)
                ) {
                    $summary->paymentType = PaymentMethodName::BANK_PAYMENT;
                    $bankPaymentResponse = new BankPaymentResponse();
                    $bankPaymentResponse->iban = $response->payment_method->bank_transfer->iban ?? null;
                    $bankPaymentResponse->maskedIbanLast4 = $response->payment_method->bank_transfer->masked_iban_last4 ?? null;
                    $bankPaymentResponse->accountNumber = $response->payment_method->bank_transfer->account_number ?? null;
                    $bankPaymentResponse->accountName = $response->payment_method->bank_transfer->bank->name ?? null;
                    $bankPaymentResponse->sortCode = $response->payment_method->bank_transfer->bank->code ?? null;
                    $bankPaymentResponse->remittanceReferenceValue =
                        $response->payment_method->bank_transfer->remittance_reference->value ?? null;
                    $bankPaymentResponse->remittanceReferenceType =
                        $response->payment_method->bank_transfer->remittance_reference->type ?? null;
                    $bankPaymentResponse->redirectUrl = self::normalizeRedirectUrl(
                        is_string($response->payment_method->redirect_url ?? null)
                            ? $response->payment_method->redirect_url
                            : null
                    );
                    $summary->bankPaymentResponse = $bankPaymentResponse;
                    $summary->accountNumberLast4 = $response->payment_method->bank_transfer->masked_account_number_last4 ?? null;

                } else {
                    /** map APMs (Paypal) response info */
                    $apm = $response->payment_method->apm;
                    $alternativePaymentResponse = new AlternativePaymentResponse();
                    $alternativePaymentResponse->redirectUrl = self::normalizeRedirectUrl(
                        is_string($response->payment_method->redirect_url ?? null) ?
                            $response->payment_method->redirect_url : null
                    );
                    $alternativePaymentResponse->providerName = !empty($apm->provider) ? $apm->provider : null;
                    $alternativePaymentResponse->providerReference = !empty($apm->provider_reference) ? $apm->provider_reference : null;
                    $summary->alternativePaymentResponse = $alternativePaymentResponse;
                    $summary->paymentType = PaymentMethodName::APM;
                }
            }
            /** map BNPL response info */
            if (isset($response->payment_method->bnpl)) {
                $bnpl = $response->payment_method->bnpl;
                $bnplResponse = new BNPLResponse();
                $bnplResponse->providerName = $bnpl->provider ?? null;
                $summary->bnplResponse = $bnplResponse;
                $summary->paymentType = PaymentMethodName::BNPL;
            }
            if (isset($paymentMethod->authentication)) {
                $summary->threeDSecure = self::map3DSInfo($paymentMethod->authentication);
            }
        }


        $summary->fraudManagementResponse = !empty($response->risk_assessment) ?
            self::mapFraudManagement($response->risk_assessment) : null;
        if (!empty($response->currency_conversion)) {
            $summary->dccRateData = self::mapDccInfo($response->currency_conversion);
        }
        $summary->cashBackAmount = !empty($response->cashback_amount) ?
            StringUtils::toAmount($response->cashback_amount, $response->currency ?? null) : null;
        $summary->merchantAmount = !empty($response->merchant_amount) ?
            StringUtils::toAmount($response->merchant_amount, $response->merchant_currency ?? null) : null;
        $summary->merchantCurrency = $response->merchant_currency ?? null;
        $summary->gratuityAmount = !empty($response->gratuity_amount) ?
            StringUtils::toAmount($response->gratuity_amount, $response->currency ?? null) : null;

        /** map Installment transaction Report response info */
        if (!empty($response->installment)) {
            $summary->installment =  $response->installment;
        }
        return $summary;
    }

    /**
     * Map the response from the search deposit request
     *
     * @param Object $response
     *
     * @return DepositSummary
     * @throws Exception
     */
    public static function mapDepositSummary(object $response): DepositSummary
    {
        $summary = new DepositSummary();
        $summary->depositId = $response->id;
        $summary->depositDate = new DateTime($response->time_created);
        $summary->status = $response->status;
        $summary->type = $response->funding_type;
        $summary->amount = StringUtils::toAmount($response->amount, $response->currency ?? null);
        $summary->currency = $response->currency;
        if (isset($response->system)) {
            self::mapSystemResponse($summary, $response->system);
        }
        if (isset($response->sales)) {
            $sales = $response->sales;
            $summary->salesTotalCount = $sales->count ?? 0;
            $summary->salesTotalAmount = isset($sales->amount) ?
                StringUtils::toAmount($sales->amount, $response->currency ?? null) : 0;
        }

        if (isset($response->refunds)) {
            $refunds = $response->refunds;
            $summary->refundsTotalCount = $refunds->count ?? 0;
            $summary->refundsTotalAmount = isset($refunds->amount) ?
                StringUtils::toAmount($refunds->amount, $response->currency ?? null) : 0;
        }

        if (isset($response->tax)) {
            $summary->taxTotalCount = $response->tax->count ?? 0;
            $summary->taxTotalAmount = isset($response->tax->amount) ?
                StringUtils::toAmount($response->tax->amount, $response->currency ?? null) : 0;
        }

        if (isset($response->disputes)) {
            $disputes = $response->disputes;
            $summary->chargebackTotalCount = $disputes->chargebacks->count ?? 0;
            $summary->chargebackTotalAmount = isset($disputes->chargebacks->amount) ?
                StringUtils::toAmount($disputes->chargebacks->amount, $response->currency ?? null) : 0;

            $summary->adjustmentTotalCount = $disputes->reversals->count ?? 0;
            $summary->adjustmentTotalAmount = isset($disputes->reversals->amount) ?
                StringUtils::toAmount($disputes->reversals->amount, $response->currency ?? null) : 0;
        }

        $summary->feesTotalAmount = isset($response->fees->amount) ? StringUtils::toAmount($response->fees->amount, $response->currency ?? null) : 0;

        return $summary;
    }

    /**
     * Map the response from the search dispute response
     *
     * @param Object $response
     *
     * @return DisputeSummary
     * @throws Exception
     */
    public static function mapDisputeSummary(object $response): DisputeSummary
    {
        $summary = new DisputeSummary();
        $summary->caseId = $response->id;
        $summary->caseIdTime = !empty($response->time_created) ? new DateTime($response->time_created) : null;
        $summary->caseStatus = $response->status;
        $summary->statusTimeCreated = !empty($response->status_time_created)
            ? new DateTime($response->status_time_created)
            : null;
        $summary->caseStage = $response->stage;
        $summary->disputeStageTime =
            (!empty($response->stage_time_created) ? new DateTime($response->stage_time_created) : null);
        $summary->caseAmount = StringUtils::toAmount($response->amount, $response->currency ?? null);
        $summary->caseCurrency = $response->currency;
        $summary->merchantId = $response->merchant_id ?? null;
        $summary->accountId = $response->account_id ?? null;
        $summary->accountName = $response->account_name ?? null;
        $summary->acquirerCode = $response->acquirer_code ?? null;
            $summary->merchantAmount =
                isset($response->merchant_amount) && $response->merchant_amount !== '' ?
                    StringUtils::toAmount($response->merchant_amount, $response->merchant_currency ?? null)
                    : null;
        $summary->merchantCurrency = $response->merchant_currency ?? null;
            $summary->netFinancialAmount =
                isset($response->net_financial_amount) && $response->net_financial_amount !== '' ?
                    StringUtils::toAmount($response->net_financial_amount, $response->net_financial_currency ?? null)
                    : null;
        $summary->netFinancialCurrency = $response->net_financial_currency ?? null;
        $summary->netFinancialFunding = $response->net_financial_funding ?? null;

        if (isset($response->system)) {
            $system = $response->system;
            $summary->caseMerchantId = $system->mid ?? ($response->merchant_id ?? null);
            $summary->merchantId = $response->merchant_id ?? ($system->mid ?? null);
            $summary->merchantHierarchy = $system->hierarchy ?? null;
            $summary->merchantName = $response->merchant_name ?? ($system->name ?? null);
            $summary->merchantDbaName = $system->dba ?? null;
            $summary->merchantDeviceIdentifier = $system->tid ?? null;
            $summary->systemTid = $system->tid ?? null;
            $summary->systemDba = $system->dba ?? null;
        } else {
            $summary->caseMerchantId = $response->merchant_id ?? null;
            $summary->merchantId = $response->merchant_id ?? null;
            $summary->merchantName = $response->merchant_name ?? null;
            $summary->merchantHierarchy = null;
            $summary->merchantDbaName = null;
            $summary->merchantDeviceIdentifier = null;
        }

        $card = null;
        if (!empty($response->payment_method->card)) {
            $card = $response->payment_method->card;
            $summary->transactionMaskedCardNumber = $card->number ?? null;
        }
        if (!empty($response->transaction)) {
            $summary->transactionTime = $response->transaction->time_created;
            $summary->transactionType = $response->transaction->type;
            $summary->transactionAmount = StringUtils::toAmount($response->transaction->amount, $response->transaction->currency ?? null);
            $summary->transactionCurrency = $response->transaction->currency;
            $summary->transactionReferenceNumber = $response->transaction->reference;
            $summary->transactionOrderReference =
                $response->transaction->order->reference ?? ($response->order->reference ?? null);

            $transactionPaymentMethod = $response->transaction->payment_method ?? (
                !empty($response->transaction->provider) && !empty($response->transaction->provider->payment_method)
                    ? $response->transaction->provider->payment_method
                    : null
            );

            if (!empty($transactionPaymentMethod->card)) {
                $card = $transactionPaymentMethod->card;
                $summary->transactionMaskedCardNumber = $card->masked_number_first6last4 ?? ($card->number ?? null);
                $summary->transactionAuthCode = $card->authcode ?? null;
                $summary->transactionBrandReference = $card->brand_reference ?? null;
            }
        }
        if (!empty($response->documents)) {
            foreach ($response->documents as $document) {
                if (!empty($document->id)) {
                    $disputeDocument = new DisputeDocument();
                    $disputeDocument->id = $document->id;
                    $disputeDocument->type = !empty($document->type) ? $document->type : null;
                    $summary->documents[] = $disputeDocument;
                }
            }
        }

        if (!empty($card)) {
            $summary->transactionARN = $card->arn;
            $summary->transactionCardType = $card->brand;
        }
        $summary->reasonCode = $response->reason_code;
        $summary->reason = $response->reason_description;
        $summary->respondByDate = !empty($response->time_to_respond_by) ?
            new DateTime($response->time_to_respond_by) : null;
        $summary->result = $response->result;
        $summary->fundingType = $response->funding_type ?? null;
        $summary->lastAdjustmentAmount = !empty($response->last_adjustment_amount) ?
            StringUtils::toAmount($response->last_adjustment_amount, $response->last_adjustment_currency ?? null) : null;
        $summary->lastAdjustmentCurrency = $response->last_adjustment_currency ?? null;
        $summary->lastAdjustmentFunding = $response->last_adjustment_funding ?? null;
        $summary->lastAdjustmentTimeCreated = $response->last_adjustment_time_created ?? null;
        $summary->depositDate = !empty($response->deposit_time_created) ? $response->deposit_time_created : null;
        $summary->depositReference = !empty($response->deposit_id) ? $response->deposit_id : null;
        $summary->disputeCustomerAmount = !empty($response->payer_amount) ?
            StringUtils::toAmount($response->payer_amount, $response->payer_currency ?? null) : null;
        $summary->disputeCustomerCurrency = $response->payer_currency ?? null;
        if (!empty($response->payment_method_provider)) {
            foreach ($response->payment_method_provider as $providerPaymentMethod) {
                if (!empty($providerPaymentMethod->comment)) {
                    $summary->issuerComment[] = $providerPaymentMethod->comment;
                }
                if (!empty($providerPaymentMethod->reference)) {
                    $summary->issuerCaseNumber[] = $providerPaymentMethod->reference;
                }
            }
        }
        $summary->orderId = $response->order->reference ?? null;
        $summary->responseCode = self::normalizeResponseCode(
            $response->action->result_code ?? $response->result_code ?? $response->response_code ?? null,
            $response->status ?? null
        );

        return $summary;
    }

    /**
     * Map the store payment methods report response
     *
     * @param $response
     *
     * @return StoredPaymentMethodSummary
     * @throws Exception
     */
    public static function mapStoredPaymentMethodSummary($response): StoredPaymentMethodSummary
    {
        $summary = new StoredPaymentMethodSummary();
        $summary->paymentMethodId = $response->id;
        $summary->timeCreated = !empty($response->time_created) ? new DateTime($response->time_created) : '';
        $summary->status = !empty($response->status) ? $response->status : '';
        $summary->reference = !empty($response->reference) ? $response->reference : '';
        $summary->cardHolderName = !empty($response->name) ? $response->name : '';
        if (!empty($response->card)) {
            $card = $response->card;
            $summary->cardType = !empty($card->brand) ? $card->brand : '';
            $summary->cardNumberLastFour = !empty($card->number_last4) ? $card->number_last4 : '';
            $summary->cardExpMonth = !empty($card->expiry_month) ? $card->expiry_month : '';
            $summary->cardExpYear = !empty($card->expiry_year) ? $card->expiry_year : '';
        }

        return $summary;
    }

    /**
     * @throws Exception
     */
    public static function mapActionsSummary($response): ActionSummary
    {
        $summary = new ActionSummary();

        $summary->id = $response->id;
        $summary->timeCreated = !empty($response->time_created) ? new DateTime($response->time_created) : null;
        $summary->type = !empty($response->type) ? $response->type : null;
        $summary->resource = !empty($response->resource) ? $response->resource : null;
        $summary->resourceId = !empty($response->resource_id) ? $response->resource_id : null;
        $summary->resourceStatus = !empty($response->resource_status) ? $response->resource_status : null;
        $summary->version = !empty($response->version) ? $response->version : null;
        $summary->httpResponseCode = !empty($response->http_response_code) ? $response->http_response_code : null;
        $summary->responseCode = !empty($response->response_code) ? $response->response_code : null;
        $summary->responseDetailedCode = !empty($response->response_detailed_code) ? $response->response_detailed_code : null;
        $summary->responseDetailedMessage = !empty($response->response_detailed_message) ? $response->response_detailed_message : null;
        $summary->appId = !empty($response->app_id) ? $response->app_id : null;
        $summary->appName = !empty($response->app_name) ? $response->app_name : null;
        $summary->email = !empty($response->email) ? $response->email : null;
        $summary->merchantId = !empty($response->merchant_id) ? $response->merchant_id : null;
        $summary->merchantName = !empty($response->merchant_name) ? $response->merchant_name : null;
        $summary->accountName = !empty($response->account_name) ? $response->account_name : null;
        $summary->accountId = !empty($response->account_id) ? $response->account_id : null;
        $summary->resourceParentId = !empty($response->resource_parent_id) ? $response->resource_parent_id : null;
        $summary->resourceRequestUrl = !empty($response->resource_request_url) ? $response->resource_request_url : null;
        $summary->sourceLocation = !empty($response->source_location) ? $response->source_location : null;
        $summary->destinationLocation = !empty($response->destination_location) ? $response->destination_location : null;
        $summary->rawRequest = $summary->messageReceived = !empty($response->message_received) ? $response->message_received : null;
        $summary->rawResponse = $summary->messageSent = !empty($response->message_sent) ? $response->message_sent : null;
        $summary->metrics = !empty($response->metrics) ? $response->metrics : null;
        $summary->totalTimeMilliseconds = !empty($response->total_time_milliseconds) ? $response->total_time_milliseconds : null;
        $summary->totalTimeDownstreamMilliseconds = !empty($response->total_time_downstream_milliseconds) ? $response->total_time_downstream_milliseconds : null;
        $summary->action = self::mapActionMetadata($response->action ?? null);

        return $summary;
    }

    public static function mapRiskAssessmentResponse($response): RiskAssessment
    {
        $riskAssessment = new RiskAssessment();
        $riskAssessment->id = $response->id;
        $riskAssessment->timeCreated = $response->time_created;
        $riskAssessment->status = $response->status ?? null;
        $riskAssessment->amount = isset($response->amount) ?
            StringUtils::toAmount($response->amount, $response->currency ?? null) : null;
        $riskAssessment->currency = $response->currency ?? null;
        $riskAssessment->merchantId = $response->merchant_id ?? null;
        $riskAssessment->merchantName = $response->merchant_name ?? null;
        $riskAssessment->accountId = $response->account_id ?? null;
        $riskAssessment->accountName = $response->account_name ?? null;
        $riskAssessment->reference = $response->reference ?? null;
        $riskAssessment->responseCode = self::normalizeResponseCode(
            $response->action->result_code ?? $response->result_code ?? $response->response_code ?? null,
            $response->status ?? null
        );
        $riskAssessment->responseMessage = $response->result ?? null;
        if (isset($response->payment_method->card)) {
            $riskAssessment->cardDetails = self::mapCardDetails($response->payment_method->card);
        }
        if (isset($response->raw_response)) {
            $rawResponse = $response->raw_response;
            $thirdPartyResponse = new ThirdPartyResponse();
            $thirdPartyResponse->platform = $rawResponse->platform;
            $thirdPartyResponse->data = $rawResponse->data;
            $riskAssessment->thirdPartyResponse = $thirdPartyResponse;
        }
        $riskAssessment->actionId = $response->action->id ?? null;

        return $riskAssessment;
    }

    public static function mapCardDetails($paymentMethod): Card
    {
        $card = new Card();
        $card->maskedNumberLast4 = $paymentMethod->masked_number_last4 ?? null;
        $card->maskedCardNumber = $paymentMethod->masked_number_first6last4 ?? null;
        $card->brand = $paymentMethod->brand ?? null;
        $card->brandReference = $paymentMethod->brand_reference ?? null;
        $card->bin = $paymentMethod->bin ?? null;
        $card->binCountry = $paymentMethod->bin_country ?? null;
        $card->accountType = $paymentMethod->account_type ?? null;
        $card->issuer = $paymentMethod->issuer ?? null;
        $card->cardNumber = $paymentMethod->number ?? null;
        $card->cardExpMonth = $paymentMethod->expiry_month ?? null;
        $card->cardExpYear = $paymentMethod->expiry_year ?? null;
        $card->cvnResponseMessage = $paymentMethod->cvv_result ?? null;
        $card->avsAddressResponse = $paymentMethod->avs_address_result ?? null;
        $card->avsResponseCode = $paymentMethod->avs_postal_code_result ?? null;
        $card->tagResponse = $paymentMethod->tag_response ?? null;
        $card->entryMode = $paymentMethod->entry_mode ?? null;
        $card->funding = $paymentMethod->funding ?? null;
        $card->track = $paymentMethod->track ?? null;
        $card->trackNumber = $paymentMethod->track_number ?? $paymentMethod->trackNumber ?? null;
        $card->tag = $paymentMethod->tag ?? null;
        $card->chipCondition = $paymentMethod->chip_condition ?? null;
        $card->pinBlock = $paymentMethod->pin_block ?? null;
        if (!empty($paymentMethod->encryption)) {
            $card->encryption = is_object($paymentMethod->encryption)
                ? $paymentMethod->encryption
                : (object) $paymentMethod->encryption;
        }

        return $card;
    }

    /**
     * @param Object $response
     * @return Transaction
     */
    public static function mapResponseSecure3D(object $response): Transaction
    {
        $transaction = new Transaction();
        $transaction->threeDSecure = self::mapAuthenticationResource($response);

        return $transaction;
    }

    public static function mapAuthenticationListResponse(object $response): PagedResult
    {
        $pageInfo = self::setPagingInfo($response);
        foreach ($response->authentications ?? [] as $authentication) {
            $pageInfo->result[] = self::mapAuthenticationResource($authentication);
        }

        return $pageInfo;
    }

    private static function mapAuthenticationResource(object $response): ThreeDSecure
    {
        $threeDSecure = new ThreeDSecure();
        $threeDs = $response->three_ds ?? (object) [];
        $notifications = $response->notifications ?? (object) [];

        $threeDSecure->action = self::mapActionMetadata($response->action ?? null);
        $threeDSecure->actionCreateId = $response->action_create_id ?? null;
        $threeDSecure->accountId = $response->account_id ?? null;
        $threeDSecure->accountName = $response->account_name ?? null;
        $threeDSecure->channel = $response->channel ?? null;
        $threeDSecure->context = $response->context ?? null;
        $threeDSecure->country = $response->country ?? null;
        $threeDSecure->id = $response->id ?? null;
        $threeDSecure->merchantId = $response->merchant_id ?? null;
        $threeDSecure->merchantName = $response->merchant_name ?? null;
        $threeDSecure->paymentMethod = $response->payment_method ?? null;
        $threeDSecure->reference = $response->reference ?? null;
        $threeDSecure->serverTransactionId = $response->id ?? null;
        $threeDSecure->status = $response->status ?? null;
        $threeDSecure->system = $response->system ?? null;
        $threeDSecure->timeCreated = $response->time_created ?? null;
        $threeDSecure->timeLastUpdated = $response->time_last_updated ?? null;
        $threeDSecure->transactionType = $response->transaction_type ?? null;

        if (!empty($threeDs->message_version)) {
            $messageVersion = $threeDs->message_version;
            $version = match (substr($messageVersion, 0, 2)) {
                '1.' => Secure3dVersion::ONE,
                '2.' => Secure3dVersion::TWO,
                default => Secure3dVersion::ANY,
            };
            $threeDSecure->messageVersion = $messageVersion;
            $threeDSecure->setVersion($version);
        }
        $threeDSecure->directoryServerStartVersion = !empty($threeDs->ds_protocol_version_start) ?
            $threeDs->ds_protocol_version_start : null;
        $threeDSecure->directoryServerEndVersion = !empty($threeDs->ds_protocol_version_end) ?
            $threeDs->ds_protocol_version_end : null;
        $threeDSecure->acsStartVersion = !empty($threeDs->acs_protocol_version_start) ?
            $threeDs->acs_protocol_version_start : null;
        $threeDSecure->acsEndVersion = !empty($threeDs->acs_protocol_version_end) ?
            $threeDs->acs_protocol_version_end : null;
        $threeDSecure->enrolled = !empty($threeDs->enrolled_status) ?
            $threeDs->enrolled_status : null;
        $threeDSecure->eci = !empty($threeDs->eci) ? $threeDs->eci : null;
        $threeDSecure->acsInfoIndicator = !empty($threeDs->acs_info_indicator) ?
            $threeDs->acs_info_indicator : null;
        $threeDSecure->acsReferenceNumber = $threeDs->acs_reference_number ?? null;
        $threeDSecure->providerServerTransRef = $threeDs->server_trans_ref ?? null;
        $threeDSecure->challengeMandated = !empty($threeDs->challenge_status) &&
            $threeDs->challenge_status == 'MANDATED';
        $threeDSecure->payerAuthenticationRequest = !empty($threeDs->method_data->encoded_method_data) ?
            $threeDs->method_data->encoded_method_data : null;
        $threeDSecure->issuerAcsUrl = !empty($threeDs->method_url) ? $threeDs->method_url : null;
        $threeDSecure->authenticationSource = !empty($threeDs->authentication_source) ?
            $threeDs->authentication_source : ($response->source ?? null);
        $threeDSecure->redirectUrl = $threeDs->redirect_url ?? null;
        $threeDSecure->cardHolderResponseInfo = $threeDs->cardholder_response_info ?? null;

        if (
            !empty($threeDs->acs_challenge_request_url) &&
            $threeDSecure->status == Secure3dStatus::CHALLENGE_REQUIRED
        ) {
            $threeDSecure->issuerAcsUrl = $threeDs->acs_challenge_request_url;
            $threeDSecure->payerAuthenticationRequest = !empty($threeDs->challenge_value) ?
                $threeDs->challenge_value : null;
        }
        if (
            $threeDSecure->authenticationSource == AuthenticationSource::MOBILE_SDK &&
            !empty($threeDs->mobile_data)
        ) {
            $mobileData = $threeDs->mobile_data;
            $threeDSecure->payerAuthenticationRequest = !empty($mobileData->acs_signed_content) ?
                $mobileData->acs_signed_content : null;
            $threeDSecure->acsInterface = !empty($mobileData->acs_rendering_type->acs_interface) ?
                $mobileData->acs_rendering_type->acs_interface : null;
            $threeDSecure->acsUiTemplate = !empty($mobileData->acs_rendering_type->acs_ui_template) ?
                $mobileData->acs_rendering_type->acs_ui_template : null;
        }

        if (isset($response->currency)) {
            $threeDSecure->setCurrency($response->currency);
        }
        if (isset($response->amount)) {
            $threeDSecure->setAmount(StringUtils::toAmount($response->amount, $response->currency ?? null));
        }
        $threeDSecure->authenticationValue = !empty($threeDs->authentication_value) ?
            $threeDs->authentication_value : null;
        $threeDSecure->directoryServerTransactionId = !empty($threeDs->ds_trans_ref) ?
            $threeDs->ds_trans_ref : null;
        $threeDSecure->acsTransactionId = !empty($threeDs->acs_trans_ref) ?
            $threeDs->acs_trans_ref : null;
        $threeDSecure->statusReason = !empty($threeDs->status_reason) ?
            $threeDs->status_reason : null;
        $threeDSecure->messageCategory = !empty($threeDs->message_category) ?
            $threeDs->message_category : null;
        $threeDSecure->messageType = !empty($threeDs->message_type) ?
            $threeDs->message_type : null;
        $threeDSecure->sessionDataFieldName = !empty($threeDs->session_data_field_name) ?
            $threeDs->session_data_field_name : null;
        $threeDSecure->challengeReturnUrl = !empty($notifications->challenge_return_url) ?
            $notifications->challenge_return_url : ($notifications->return_url ?? null);
        $threeDSecure->threeDSMethodReturnUrl = $notifications->three_ds_method_return_url ?? null;
        $threeDSecure->statusUrl = $notifications->status_url ?? null;
        $threeDSecure->decoupledChallengeReturnUrl = $notifications->decoupled_challenge_return_url ?? null;
        $threeDSecure->liabilityShift = !empty($threeDs->liability_shift) ?
            $threeDs->liability_shift : null;
        $threeDSecure->authenticationType = !empty($threeDs->authentication_type) ?
            $threeDs->authentication_type : (
                !empty($threeDs->authentication_request_type) ?
                    $threeDs->authentication_request_type : null
            );
        $threeDSecure->decoupledResponseIndicator = $threeDs->acs_decoupled_response_indicator ?? null;
        $threeDSecure->whitelistStatus = !empty($threeDs->whitelist_status) ?
            $threeDs->whitelist_status : null;
        if (!empty($threeDs->message_extension)) {
            foreach ($threeDs->message_extension as $messageExtension) {
                $msgItem = new MessageExtension();
                $msgItem->criticalityIndicator = !empty($messageExtension->criticality_indicator) ?
                    $messageExtension->criticality_indicator : null;
                $msgItem->messageExtensionData = !empty($messageExtension->data) ?
                    json_encode($messageExtension->data) : null;
                $msgItem->messageExtensionId = !empty($messageExtension->id) ? $messageExtension->id : null;
                $msgItem->messageExtensionName = !empty($messageExtension->name) ? $messageExtension->name : null;
                $threeDSecure->messageExtension[] = $msgItem;
            }
        }

        return $threeDSecure;
    }

    private static function setPagingInfo($response): PagedResult
    {
        $pageInfo = new PagedResult();
        $pageInfo->accountId = $response->account_id ?? null;
        $pageInfo->accountName = $response->account_name ?? null;
        $pageInfo->totalRecordCount = $response->total_count ?? $response->total_record_count ?? null;
        $pageInfo->currentPageSize = $response->current_page_size ?? $response->paging?->current_page_size ?? null;
        $pageInfo->pageSize = $response->paging?->page_size ?? null;
        $pageInfo->page = $response->paging?->page ?? null;
        $pageInfo->order = $response->paging?->order ?? null;
        $pageInfo->orderBy = $response->paging?->order_by ?? null;
        $pageInfo->merchantId = $response->merchant_id ?? null;
        $pageInfo->merchantName = $response->merchant_name ?? null;
        $pageInfo->filter = $response->filter ?? null;
        $pageInfo->action = self::mapActionMetadata($response->action ?? null);

        return $pageInfo;
    }

    private static function mapActionMetadata(?object $raw): ?Action
    {
        if ($raw === null) {
            return null;
        }
        $action = new Action();
        $action->id = $raw->id ?? '';
        $action->type = $raw->type ?? '';
        $action->timeCreated = $raw->time_created ?? '';
        $action->resultCode = $raw->result_code ?? '';
        $action->appId = $raw->app_id ?? '';
        $action->appName = $raw->app_name ?? '';
        return $action;
    }

    /**
     * Map response for an APM transaction
     *
     * @param Object $response
     *
     * @return Transaction
     * @throws Exception
     */
    public static function mapResponseAPM(object $response): Transaction
    {
        $apm = new AlternativePaymentResponse();
        $transaction = self::mapResponse($response);
        $paymentMethodApm = $response->payment_method->apm;
        $apm->redirectUrl = self::normalizeRedirectUrl(
            is_string($response->payment_method->redirect_url ?? null)
                ? $response->payment_method->redirect_url
                : (is_string($paymentMethodApm->redirect_url ?? null) ? $paymentMethodApm->redirect_url : null)
        );
        $apm->qrCodeImage = $response->payment_method->qr_code ?? null;
        $apm->timeCreatedReference = !empty($paymentMethodApm->time_created_reference) ?
            new DateTime($paymentMethodApm->time_created_reference) : null;
        if (is_string($paymentMethodApm->provider)) {
            $apm->providerName = $paymentMethodApm->provider;
        } elseif (is_object($paymentMethodApm->provider)) {
            $apm->providerName = $paymentMethodApm->provider->name ?? null;
            $apm->providerReference = $paymentMethodApm->provider->merchant_identifier ?? null;
            $apm->timeCreatedReference = $paymentMethodApm->provider->time_created_reference ?? null;
            // eRaty CAPTURED status details
            $apm->confirmedAccountHolder = $paymentMethodApm->provider->confirmed_account_holder ?? null;
            $apm->waitNotification = !empty($paymentMethodApm->provider->wait_notification) ?
                $paymentMethodApm->provider->wait_notification : null;
            $apm->fundStatus = !empty($paymentMethodApm->provider->fund_status) ?
                $paymentMethodApm->provider->fund_status : null;
            $apm->paymentDescription = !empty($paymentMethodApm->provider->payment_description) ?
                $paymentMethodApm->provider->payment_description : null;
            $apm->optionalRedirect = !empty($paymentMethodApm->provider->optional_redirect) ?
                $paymentMethodApm->provider->optional_redirect : null;
        }

        $apm->accountHolderName = $paymentMethodApm->provider_payer_name ?? null;
        
        // eRaty bank details (from CAPTURED status notification)
        if (!empty($paymentMethodApm->bank) && is_object($paymentMethodApm->bank)) {
            $apm->bankAccountNumber = !empty($paymentMethodApm->bank->account_number) ? $paymentMethodApm->bank->account_number : null;
            $apm->bankIban = !empty($paymentMethodApm->bank->iban) ? $paymentMethodApm->bank->iban : null;
            $apm->bankIdentifierCode = !empty($paymentMethodApm->bank->identifier_code) ? $paymentMethodApm->bank->identifier_code : null;
            $apm->bankName = !empty($paymentMethodApm->bank->name) ? $paymentMethodApm->bank->name : null;
        }
        
        $apm->ack = $paymentMethodApm->ack ?? null;
        $apm->sessionToken = !empty($paymentMethodApm->session_token) ? $paymentMethodApm->session_token : null;
        $apm->correlationReference = $paymentMethodApm->correlation_reference ?? null;
        $apm->versionReference = $paymentMethodApm->version_reference ?? null;
        $apm->buildReference = $paymentMethodApm->build_reference ?? null;
        $apm->category = $paymentMethodApm->category ?? null;
        $apm->paymentPlan = $paymentMethodApm->payment_plan ?? null;
        if (!empty($paymentMethodApm->terms)) {
            $terms = new Terms();
            $terms->id = $paymentMethodApm->terms->id ?? null;
            $terms->timeUnit = $paymentMethodApm->terms->time_unit ?? null;
            $terms->timeUnitNumbers = isset($paymentMethodApm->terms->time_unit_numbers)
                ? (string) $paymentMethodApm->terms->time_unit_numbers
                : (isset($paymentMethodApm->terms->count) ? (string) $paymentMethodApm->terms->count : null);
            $terms->time_unit = $paymentMethodApm->terms->time_unit ?? null;
            $terms->count = isset($paymentMethodApm->terms->count) ? (string) $paymentMethodApm->terms->count : null;
            $terms->mode = $paymentMethodApm->terms->mode ?? null;
            $apm->terms = $terms;
        }

        $apm->transactionReference = !empty($paymentMethodApm->transaction_reference) ?
            $paymentMethodApm->transaction_reference : null;
        $apm->secureAccountReference = !empty($paymentMethodApm->secure_account_reference) ?
            $paymentMethodApm->secure_account_reference : null;
        $apm->reasonCode = !empty($paymentMethodApm->reason_code) ? $paymentMethodApm->reason_code : null;
        $apm->pendingReason = !empty($paymentMethodApm->pending_reason) ? $paymentMethodApm->pending_reason : null;
        $apm->grossAmount = !empty($paymentMethodApm->gross_amount) ?
            StringUtils::toAmount($paymentMethodApm->gross_amount, $response->currency ?? null) : null;
        $apm->paymentTimeReference = !empty($paymentMethodApm->payment_time_reference) ?
            new DateTime($paymentMethodApm->payment_time_reference) : null;
        $apm->paymentType = !empty($paymentMethodApm->payment_type) ? $paymentMethodApm->payment_type : null;
        $apm->paymentStatus = !empty($paymentMethodApm->payment_status) ? $paymentMethodApm->payment_status : null;
        $apm->type = !empty($paymentMethodApm->type) ? $paymentMethodApm->type : null;
        $apm->protectionEligibilty = !empty($paymentMethodApm->protection_eligibilty) ?
            $paymentMethodApm->protection_eligibilty : null;
        $apm->feeAmount = !empty($paymentMethodApm->fee_amount) ?
            StringUtils::toAmount($paymentMethodApm->fee_amount, $response->currency ?? null) : null;
        if (!empty($response->payment_method->authorization)) {
            $authorization = $response->payment_method->authorization;
            $apm->authStatus = !empty($authorization->status) ? $authorization->status : null;
            $apm->authAmount = !empty($authorization->amount) ?
                StringUtils::toAmount($authorization->amount, $response->currency ?? null) : null;
            $apm->authAck = !empty($authorization->ack) ? $authorization->ack : null;
            $apm->authCorrelationReference = !empty($authorization->correlation_reference) ?
                $authorization->correlation_reference : null;
            $apm->authVersionReference = !empty($authorization->version_reference) ?
                $authorization->version_reference : null;
            $apm->authBuildReference = !empty($authorization->build_reference) ?
                $authorization->build_reference : null;
            $apm->authPendingReason = !empty($authorization->pending_reason) ? $authorization->pending_reason : null;
            $apm->authProtectionEligibilty = !empty($authorization->protection_eligibilty) ?
                $authorization->protection_eligibilty : null;
            $apm->authProtectionEligibiltyType = !empty($authorization->protection_eligibilty_type) ?
                $authorization->protection_eligibilty_type : null;
            $apm->authReference = !empty($authorization->reference) ? $authorization->reference : null;
        }
        $apm->nextAction = $paymentMethodApm->next_action ?? null;
        $apm->secondsToExpire = $paymentMethodApm->seconds_to_expire ?? null;
        $transaction->alternativePaymentResponse = $apm;

        return $transaction;
    }

    /**
     * Normalizes a redirect URL by collapsing duplicate slashes in the path.
     *
     * @param string|null $url
     *
     * @return string|null
     */
    private static function normalizeRedirectUrl(?string $url): ?string
    {
        if (empty($url)) {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false || !is_array($parts)) {
            return $url;
        }

        $scheme = isset($parts['scheme']) && is_string($parts['scheme']) ? $parts['scheme'] : null;
        $host = isset($parts['host']) && is_string($parts['host']) ? $parts['host'] : null;
        if ($scheme === null || $host === null) {
            return $url;
        }

        $path = isset($parts['path']) && is_string($parts['path']) ? $parts['path'] : '';
        $normalizedPath = preg_replace('#/{2,}#', '/', $path);
        if (!is_string($normalizedPath)) {
            $normalizedPath = $path;
        }

        $authority = $host;
        if (isset($parts['port']) && is_int($parts['port'])) {
            $authority .= ':' . (string) $parts['port'];
        }

        $normalized = $scheme . '://' . $authority . $normalizedPath;

        if (isset($parts['query']) && is_string($parts['query'])) {
            $normalized .= '?' . $parts['query'];
        }
        if (isset($parts['fragment']) && is_string($parts['fragment'])) {
            $normalized .= '#' . $parts['fragment'];
        }

        return $normalized;
    }

    /**
     * @param $response
     * @return PayByLinkSummary
     * @throws Exception
     */
    public static function mapPayByLinkSummary($response): PayByLinkSummary
    {
        $summary = new PayByLinkSummary();
        $summary->merchantId = $response->merchant_id ?? null;
        $summary->merchantName = $response->merchant_name ?? null;
        $summary->accountId = $response->account_id ?? null;
        $summary->accountName = $response->account_name ?? null;
        $summary->id = $response->id ?? null;
        $summary->url = $response->url ?? null;
        $summary->returnUrl = $response->notifications->return_url ?? $response->return_url ?? null;
        $summary->statusUrl = $response->notifications->status_url ?? $response->status_url ?? null;
        $summary->cancelUrl = $response->notifications->cancel_url ?? $response->cancel_url ?? null;
        $summary->status = $response->status ?? null;
        $summary->type = $response->type ?? null;
        $summary->usageMode = $response->usage_mode ?? null;
        $summary->usageLimit = $response->usage_limit ?? null;
        $summary->reference = $response->reference ?? null;
        $summary->name = $response->name ?? null;
        $summary->description = $response->description ?? null;
        $summary->viewedCount = $response->viewed_count ?? null;
        $summary->expirationDate = !empty($response->expiration_date) ?
            new DateTime($response->expiration_date) : null;

        $summary->shippable = $response->shippable ?? null;
        $summary->usageCount = $response->usage_count ?? null;
        $summary->images = $response->images ?? null;
        $summary->shippingAmount = $response->shipping_amount ?? null;

        if (!empty($response->transactions)) {
            $summary->amount =
                StringUtils::toAmount($response->transactions->amount, $response->transactions->currency ?? null);
            $summary->currency = $response->transactions->currency ?? null;
            $summary->allowedPaymentMethods = $response->transactions->allowed_payment_methods ?? null; //@TODO check
            if (!empty($response->transactions->transaction_list)) {
                foreach ($response->transactions->transaction_list as $transaction) {
                    $summary->transactions[] = self::createTransactionSummary($transaction);
                }
            }
        }

        return $summary;
    }

    /**
     * @throws Exception
     */
    public static function mapPayByLinkResponse($response): PayByLinkResponse
    {
        $payByLinkResponse = new PayByLinkResponse();
        $payByLinkResponse->id = $response->id ?? null;
        $payByLinkResponse->accountId = $response->account_id ?? null;
        $payByLinkResponse->accountName = $response->account_name ?? null;
        $payByLinkResponse->merchantId = $response->merchant_id ?? null;
        $payByLinkResponse->merchantName = $response->merchant_name ?? null;
        $payByLinkResponse->url = $response->url ?? null;
        $payByLinkResponse->returnUrl = $response->notifications->return_url ?? $response->return_url ?? null;
        $payByLinkResponse->statusUrl = $response->notifications->status_url ?? $response->status_url ?? null;
        $payByLinkResponse->cancelUrl = $response->notifications->cancel_url ?? $response->cancel_url ?? null;
        $payByLinkResponse->status = $response->status ?? null;
        $payByLinkResponse->type = $response->type ?? null;
        $payByLinkResponse->usageMode = $response->usage_mode ?? null;
        $payByLinkResponse->usageLimit = $response->usage_limit ?? null;
        $payByLinkResponse->usageCount = $response->usage_count ?? null;
        $payByLinkResponse->reference = $response->reference ?? null;
        $payByLinkResponse->name = $response->name ?? null;
        $payByLinkResponse->description = $response->description ?? null;
        $payByLinkResponse->viewedCount = $response->viewed_count ?? null;
        $payByLinkResponse->expirationDate = !empty($response->expiration_date) ? new DateTime($response->expiration_date) : null;
        $payByLinkResponse->isShippable = $response->shippable ?? null;
        $payByLinkResponse->shippable = $response->shippable ?? null;
        $payByLinkResponse->shippingAmount = $response->shipping_amount ?? null;
        $payByLinkResponse->images = $response->images ?? null;
        $payByLinkResponse->allowedPaymentMethods =
            $response->transactions->allowed_payment_methods ?? $response->allowed_payment_methods ?? null;

        return $payByLinkResponse;
    }

    /**
     * Create a new TransactionSummary object
     *
     * @param $response
     *
     * @return TransactionSummary
     * @throws Exception
     */
    private static function createTransactionSummary($response): TransactionSummary
    {
        $transaction = new TransactionSummary();
        $transaction->transactionId = $response->id ?? null;
        $timeCreated = self::validateStringDate($response->time_created);
        $transaction->transactionDate = !empty($timeCreated) ? new DateTime($timeCreated) : '';
        $transaction->transactionStatus = $response->status;
        $transaction->transactionType = $response->type;
        $transaction->channel = !empty($response->channel) ? $response->channel : null;
        $transaction->amount = StringUtils::toAmount($response->amount, $response->currency ?? null);
        $transaction->currency = $response->currency;
        $transaction->referenceNumber = $transaction->clientTransactionId = $response->reference;
        $transaction->description = $response->description ?? null;
        $transaction->fingerprint = $response->payment_method->fingerprint ?? null;
        $transaction->fingerprintIndicator = $response->payment_method->fingerprint_presence_indicator ?? null;

        return $transaction;
    }

    /**
     * @param $response
     * @param Transaction $transaction
     *
     * @return Transaction
     */
    private static function mapBNPLResponse($response, Transaction $transaction): Transaction
    {
        $transaction->paymentMethodType = PaymentMethodType::BNPL;
        $bnplResponse = new BNPLResponse();
        $bnplResponse->redirectUrl = self::normalizeRedirectUrl(
            is_string($response->payment_method->redirect_url ?? null) ? $response->payment_method->redirect_url : null
        );
        $bnplResponse->providerName = !empty($response->payment_method->bnpl->provider) ?
            $response->payment_method->bnpl->provider : null;
        $transaction->bnplResponse = $bnplResponse;

        return $transaction;
    }

    private static function mapMerchantAccountSummary($account): MerchantAccountSummary
    {
        $merchantAccountSummary = new MerchantAccountSummary();
        $merchantAccountSummary->id = $account->id ?? null;
        $merchantAccountSummary->type = $account->type ?? null;
        $merchantAccountSummary->name = $account->name ?? null;
        $merchantAccountSummary->status = $account->status ?? null;
        $merchantAccountSummary->merchantId = $account->merchant_id ?? null;
        $merchantAccountSummary->merchantName = $account->merchant_name ?? null;
        $merchantAccountSummary->timeCreated = !empty($account->time_created) ? new DateTime($account->time_created) : null;
        $merchantAccountSummary->timeLastUpdated = !empty($account->time_last_updated) ? new DateTime($account->time_last_updated) : null;
        $merchantAccountSummary->emailId = $account->email_id ?? null;
        $merchantAccountSummary->cardReplacementReason = $account->card_replacement_reason ?? null;
        $merchantAccountSummary->permissions = $account->permissions ?? null;
        $merchantAccountSummary->countries = $account->countries ?? null;
        $merchantAccountSummary->channels = $account->channels ?? null;
        $merchantAccountSummary->currencies = $account->currencies ?? null;
        $merchantAccountSummary->paymentMethods = $account->payment_methods ?? null;
        $merchantAccountSummary->configurations = $account->configurations ?? null;
        $merchantAccountSummary->statusDescription = $account->status_description ?? null;
        $merchantAccountSummary->capabilities = $account->capabilities ?? null;
        $merchantAccountSummary->paymentProcessingStatistics = $account->payment_processing_statistics ?? null;
        $merchantAccountSummary->action = self::mapActionMetadata($account->action ?? null);
        if (!empty($account->addresses)) {
            $addresses = new AddressCollection();
            foreach ($account->addresses as $key => $address) {
                $addresses->add(self::mapAddressObject($address), $key);
            }
            $merchantAccountSummary->addresses = $addresses;
        }

        return $merchantAccountSummary;
    }

    private static function mapMerchantSummary($merchant): MerchantSummary
    {
        $merchantInfo = new MerchantSummary();
        $merchantInfo->id = $merchant->id;
        $merchantInfo->name = $merchant->name;
        $merchantInfo->status = $merchant->status ?? '';
        if (!empty($merchant->links)) {
            foreach ($merchant->links as $link) {
                $userLink = new UserLinks();
                $userLink->rel = $link->rel ?? null;
                $userLink->href = $link->href ?? null;
                $merchantInfo->links[] = $userLink;
            }
        }

        return $merchantInfo;
    }

    /**
     * @param $response
     * @return User
     * @throws UnsupportedTransactionException
     * @throws Exception
     */
    public static function mapMerchantsEndpointResponse($response): User
    {
        if (empty($response->action->type)) {
            throw new UnsupportedTransactionException("Empty action type response!");
        }

        switch ($response->action->type) {
            case self::DOCUMENT_UPLOAD:
                $user = new User();
                $user->userId = $response->merchant_id ?? null;
                $user->userType = UserType::MERCHANT;
                $user->name = $response->merchant_name ?? null;
                $doc = new Document();
                $doc->name = $response->name;
                $doc->id = $response->id;
                $doc->status = $response->status;
                $doc->timeCreated = $response->time_created;
                $doc->format = $response->format;
                $doc->category = $response->function;
                $user->document = $doc;
                $user->responseCode = self::normalizeResponseCode(
                    $response->action->result_code ?? $response->result_code ?? $response->response_code ?? null,
                    $response->status ?? null
                );
                return $user;
            case self::MERCHANT_CREATE:
            case self::MERCHANT_EDIT:
            case self::MERCHANT_EDIT_INITIATED:
            case self::MERCHANT_SINGLE:
                $user = new User();
                $user->userId = $response->id;
                $user->name = $response->name ?? null;
                $user->userStatus = $response->status;
                $user->userType = $response->type;
                $user->timeCreate = !empty($response->time_created) ? new DateTime($response->time_created) : null;
                $user->timeLastUpdated = !empty($response->time_last_updated) ?
                    new DateTime($response->time_last_updated) : null;
                $user->responseCode = self::normalizeResponseCode(
                    $response->action->result_code ?? $response->result_code ?? $response->response_code ?? null,
                    $response->status ?? null
                );
                $user->statusDescription = $response->status_description ?? null;
                $user->email = $response->email ?? null;
                if (!empty($response->address)) {
                    foreach ($response->address as $address) {
                        $user->addresses[] = self::mapAddressObject($address);
                    }
                }
                if (
                    !empty($response->contact_phone->country_code) &&
                    !empty($response->contact_phone->subscriber_number)
                ) {
                    $user->contactPhone = new PhoneNumber(
                        $response->contact_phone->country_code,
                        $response->contact_phone->subscriber_number,
                        PhoneNumberType::WORK
                    );
                }
                if (!empty($response->persons)) {
                    self::mapMerchantPersonList($response->persons, $user);
                }
                if (!empty($response->payment_methods)) {
                    self::mapMerchantPaymentMethods($response->payment_methods, $user);
                }
                return $user;
            case self::FUNDS:
                $user = new User();
                $user->userId = $response->merchant_id;
                $user->name = $response->merchant_name;
                $funds = new FundsAccountDetails();
                $funds->id = $response->id;
                $funds->timeCreated = $response->time_created;
                $funds->timeLastUpdated = $response->time_last_updated ?? null;
                $funds->paymentMethodType = $response->type ?? null;
                $funds->paymentMethodName = $response->payment_method ?? null;
                $funds->status = $response->status;
                $funds->amount = StringUtils::toAmount($response->amount, $response->currency ?? null);
                $funds->currency = $response->currency ?? null;
                $funds->account = new UserAccount($response->account_id, $response->account_name);
                $user->fundsAccountDetails = $funds;
                $user->responseCode = self::normalizeResponseCode(
                    $response->action->result_code ?? $response->result_code ?? $response->response_code ?? null,
                    $response->status ?? null
                );

                return $user;
            default:
                throw new UnsupportedTransactionException(sprintf("Unknown action type %s", $response->action->type));
        }
    }

    /**
     * @throws UnsupportedTransactionException
     */
    public static function mapFileProcessingResponse($response): FileProcessor
    {
        $fp = new FileProcessor();
        switch ($response->action->type) {
            case self::FILE_CREATE:
                self::mapGeneralFileProcessingResponse($response, $fp);
                $fp->createdDate = $response->time_created;
                $fp->uploadUrl = $response->url;
                $fp->expirationDate = $response->expiration_date;
                break;
            case self::FILE_SINGLE:
                self::mapGeneralFileProcessingResponse($response, $fp);
                $fp->totalRecordCount = $response->total_record_count ?? null;
                if (!empty($response->response_files)) {
                    $fp->files = new FileList();
                    foreach ($response->response_files as $file) {
                        $f = new FileUploaded();
                        $f->url = $file->url;
                        $f->timeCreated = $file->time_created;
                        $f->expirationDate = $file->expiration_date;
                        $f->fileName = $file->name;
                        $f->fileId = $file->response_file_id;
                        $fp->files->add($f);
                    }
                }
                break;
            default:
                throw new UnsupportedTransactionException(sprintf("Unknown action type %s", $response->action->type));
        }

        return $fp;
    }

    private static function mapGeneralFileProcessingResponse($response, &$fp): void
    {
        $fp->resourceId = $response->id;
        $fp->status = $fp->responseMessage = $response->status;
        $fp->responseCode = self::normalizeResponseCode(
            $response->action->result_code ?? $response->result_code ?? $response->response_code ?? null,
            $response->status ?? null
        );
    }

    /**
     * @param $paymentMethods
     * @param User $user
     * @throws ArgumentException
     */
    private static function mapMerchantPaymentMethods($paymentMethods, User &$user): void
    {
        $pmList = new PaymentMethodList();
        foreach ($paymentMethods as $paymentMethod) {
            if (isset($paymentMethod->bank_transfer)) {
                $bankTransfer = $paymentMethod->bank_transfer;
                $pm = new ECheck();
                $pm->checkType = $bankTransfer->account_holder_type ?? null;
                $pm->accountNumber = $bankTransfer->account_number ?? null;
                $pm->accountType = $bankTransfer->account_type ?? null;
                if (isset($bankTransfer->bank)) {
                    $pm->routingNumber = $bankTransfer->bank->code ?? null;
                    $pm->bankName = $bankTransfer->bank->name ?? null;
                }
                $pm->checkHolderName = $paymentMethod->name ?? null;
            }
            if (isset($paymentMethod->card)) {
                $card = $paymentMethod->card;
                $pm = new CreditCardData();
                $pm->cardHolderName = $card->name ?? null;
                $pm->number = $card->number ?? null;
                $pm->expYear = $card->expiry_year ?? null;
            }
            $functions = $paymentMethod->functions ?? null;
            $pmList->append(['functions' => $functions, 'payment_method' => $pm]);
        }
        $user->paymentMethodList = $pmList;
    }

    private static function mapAddressObject($address, $type = null): ?Address
    {
        if (empty($address)) {
            return null;
        }
        $userAddress = new Address();
        $userAddress->streetAddress1 = $address->line_1 ?? null;
        $userAddress->streetAddress2 = $address->line_2 ?? null;
        $userAddress->streetAddress3 = $address->line_3 ?? null;
        $userAddress->city = $address->city ?? null;
        $userAddress->state = $address->state ?? null;
        $userAddress->postalCode = $address->postal_code ?? null;
        $userAddress->countryCode = $address->country ?? null;
        $userAddress->type = !empty($address->functions) ? $address->functions[0] : $type;

        return $userAddress;
    }

    private static function mapMerchantPersonList($persons, &$user): void
    {
        $personList = new PersonList();
        foreach ($persons as $person) {
            $newPerson = new Person();
            $newPerson->functions = $person->functions;
            $newPerson->firstName = $person->first_name;
            $newPerson->middleName = $person->middle_name;
            $newPerson->lastName = $person->last_name;
            $newPerson->email = $person->email;
            if (!empty($person->address)) {
                $newPerson->address = new Address();
                $newPerson->address->streetAddress1 = $person->address->line_1 ?? null;
                $newPerson->address->streetAddress2 = $person->address->line_2 ?? null;
                $newPerson->address->streetAddress3 = $person->address->line_3 ?? null;
                $newPerson->address->city = $person->address->city ?? null;
                $newPerson->address->state = $person->address->state ?? null;
                $newPerson->address->postalCode = $person->address->postal_code ?? null;
                $newPerson->address->country = $person->address->country ?? null;
            }

            $newPerson->workPhone = !empty($person->work_phone) ?
                new PhoneNumber('', $person->work_phone->subscriber_number, PhoneNumberType::WORK) : null;
            $newPerson->homePhone = !empty($person->contact_phone) ?
                new PhoneNumber('', $person->contact_phone->subscriber_number, PhoneNumberType::HOME) : null;
            $personList->append($newPerson);
        }
        $user->personList = $personList;
    }

    private static function validateStringDate($date): string
    {
        try {
            new DateTime($date);
        } catch (Exception) {
            $errors = DateTime::getLastErrors();
            if (isset($errors['error_count']) && $errors['error_count'] > 0) {
                return '';
            }
        }

        return $date;
    }

    /**
     * Map the result codes directly from the card issuer.
     *
     * @param CardIssuerResponse $cardIssuer
     * @param $cardIssuerResponse
     */
    private static function mapCardIssuerResponse(CardIssuerResponse &$cardIssuer, $cardIssuerResponse): void
    {
        $cardIssuer->result = $cardIssuerResponse->result ?? null;
        $cardIssuer->avsResult = $cardIssuerResponse->avs_result ?? null;
        $cardIssuer->cvvResult = $cardIssuerResponse->cvv_result ?? null;
        $cardIssuer->avsAddressResult = $cardIssuerResponse->avs_address_result ?? null;
        $cardIssuer->avsPostalCodeResult = $cardIssuerResponse->avs_postal_code_result ?? null;
    }

    /**
     * @param TransactionSummary|DepositSummary $summary
     * @param $system
     */
    private static function mapSystemResponse(TransactionSummary|DepositSummary &$summary, $system): void
    {
        if (!isset($system)) {
            return;
        }

        $summary->merchantId = $system->mid ?? null;
        $summary->merchantHierarchy = $system->hierarchy ?? null;
        $summary->merchantName = $system->name ?? null;
        $summary->merchantDbaName = $system->dba ?? null;
        $summary->merchantDeviceIdentifier = $system->tid ?? null;
    }

    public static function mapRecurringEntity($response, RecurringEntity $recurringEntity): ?RecurringEntity
    {
        switch (get_class($recurringEntity)) {
            case Customer::class:
                $payer = $recurringEntity;
                $payer->id = $response->id;
                $payer->key = $response->reference;
                if (!empty($response->first_name)) {
                    $payer->firstName = $response->first_name;
                }
                if (!empty($response->last_name)) {
                    $payer->lastName = $response->last_name;
                }
                if (!empty($response->payment_methods)) {
                    $payer->paymentMethods = [];
                    foreach ($response->payment_methods as $paymentMethod) {
                        $payer->paymentMethods[] = $paymentMethod;
                    }
                }
                return $payer;
            default:
                return null;
        }
    }

    private static function map3DSInfo(object $response) : ?ThreeDSecure
    {
        $threeDS = new ThreeDSecure();
        $threeDS->serverTransactionId = $response->id ?? null;
        $threeDSNode = $response->three_ds ?? null;
        if (empty($threeDSNode)) {
            return null;
        }
        $threeDS->messageVersion = $threeDSNode->message_version ?? null;
        $threeDS->eci = $threeDSNode->eci ?? null;
        $threeDS->threeDSecure_status = $threeDSNode->status ?? null;
        $threeDS->authenticationValue = $threeDSNode->value ?? null;
        $threeDS->providerServerTransRef = $threeDSNode->server_trans_ref ?? null;
        $threeDS->directoryServerTransactionId = $threeDSNode->ds_trans_ref ?? null;
        $threeDS->exemptStatus = $threeDSNode->exempt_status ?? null;
        $threeDS->cavv = $threeDSNode->cavv_result ?? null;

        return $threeDS;
    }

    /**
     * @param $response
     * @param Installment $installment
     *
     * @return Installment
     */
    public static function mapInstallmentResponse($response, Installment $installment): Installment
    {
        $installment->id = $response->id ?? null;
        $installment->timeCreated = $response->time_created ?? null;
        $installment->type = $response->type ?? null;
        $installment->status = $response->status ?? null;
        $installment->channel = $response->channel ?? null;
        $installment->amount = $response->amount ?? null;
        $installment->currency = $response->currency ?? null;
        $installment->country = $response->country ?? null;
        $installment->merchantId = $response->merchant_id ?? null;
        $installment->merchantName = $response->merchant_name ?? null;
        $installment->accountId = $response->account_id ?? null;
        $installment->accountName = $response->account_name ?? null;
        $installment->reference = $response->reference ?? null;
        $installment->program = $response->program ?? null;
        
        // Visa installment specific fields
        if (!empty($response->funding_mode)) {
            $installment->funding_mode = $response->funding_mode;
        }
        if (!empty($response->eligible_plans)) {
            $installment->eligible_plans = $response->eligible_plans;
        }
        
        // Map terms array from response
        if (!empty($response->terms)) {
            $installment->terms = $response->terms;
        }
        
        if (!empty($response->payment_method)) {
            // Only set these if they exist in the response
            if (isset($response->payment_method->result)) {
                $installment->result = $response->payment_method->result;
            }
            if (isset($response->payment_method->entry_mode)) {
                $installment->entryMode = $response->payment_method->entry_mode;
            }
            if (isset($response->payment_method->usage_mode)) {
                $installment->usage_mode = $response->payment_method->usage_mode;
            }
            if (isset($response->payment_method->message)) {
                $installment->message = $response->payment_method->message;
            }

            if (!empty($response->payment_method->card)) {
                $cardData = $response->payment_method->card;
                $card = new Card();
                if (isset($cardData->brand)) {
                    $card->brand = $cardData->brand;
                }
                if (isset($cardData->masked_number_last4)) {
                    $card->maskedNumberLast4 = $cardData->masked_number_last4;
                }
                if (isset($cardData->expiry_month)) {
                    $card->cardExpMonth = $cardData->expiry_month;
                }
                if (isset($cardData->expiry_year)) {
                    $card->cardExpYear = $cardData->expiry_year;
                }
                if (isset($cardData->authcode)) {
                    $card->authCode = $cardData->authcode;
                }
                if (isset($cardData->brand_reference)) {
                    $card->brandReference = $cardData->brand_reference;
                }
                $installment->card = $card;
            }
        }
     
        if (!empty($response->action)) {
            $action = new Action();
            $action->id = $response->action->id;
            $action->type = $response->action->type;
            $action->timeCreated = $response->action->time_created;
            $action->resultCode = $response->action->result_code;
            $action->appId = $response->action->app_id;
            $action->appName = $response->action->app_name;
            $installment->action = $action;
        }

        if (!empty($response->terms)) {
            // For installment query responses, terms is an array of plan objects
            // For other responses, terms is a single Terms object
            if (is_array($response->terms)) {
                // Keep as array for installment query results
                $installment->terms = $response->terms;
            } else {
                // Map as Terms entity for other cases
                $terms = new Terms();
                // Map both old and new field names for compatibility
                $terms->id = $response->terms->id ?? $response->Id ?? null;
                $terms->timeUnit = $response->terms->time_unit ?? $response->time_unit ?? null;
                $terms->timeUnitNumbers = $response->terms->time_unit_numbers ?? $response->time_unit_numbers ?? null;
                
                // Visa installment specific term fields
                $terms->time_unit = $response->terms->time_unit ?? null;
                $terms->max_time_unit_number = $response->terms->max_time_unit_number ?? null;
                $terms->max_amount = $response->terms->max_amount ?? null;
                
                $installment->terms = $terms;
            }
        }
        return $installment;
    }

    /**
     * Map payer response from GPAPI
     *
     * @param object $response The raw API response object
     * @return Payer The mapped payer entity
     */
    public static function mapPayerResponse(object $response): Payer
    {
        $payer = new Payer();
        $payer->id = $response->id ?? null;
        $payer->reference = $response->reference ?? null;
        $payer->firstName = $response->first_name ?? null;
        $payer->lastName = $response->last_name ?? null;
        $payer->email = $response->email ?? null;

        // Map payment methods if present
        if (!empty($response->payment_methods)) {
            $payer->paymentMethods = $response->payment_methods;
        }
        return $payer;
    }
}