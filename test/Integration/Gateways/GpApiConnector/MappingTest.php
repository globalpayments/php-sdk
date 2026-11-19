<?php

namespace Gateways\GpApiConnector;

use GlobalPayments\Api\Builders\RequestBuilder\GpApi\GpApiAuthorizationRequestBuilder;
use GlobalPayments\Api\Entities\Enums\Channel;
use GlobalPayments\Api\Entities\Enums\DccRateType;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Exceptions\GatewayException;
use PHPUnit\Framework\TestCase;
use GlobalPayments\Api\Builders\RequestBuilder\GpApi\GpApiReportRequestBuilder;
use GlobalPayments\Api\Builders\TransactionReportBuilder;
use GlobalPayments\Api\Entities\Enums\ReportType;
use GlobalPayments\Api\Entities\GpApi\AccessTokenInfo;
use GlobalPayments\Api\Entities\GpApi\GpApiRequest;
use GlobalPayments\Api\Gateways\GatewayResponse;
use GlobalPayments\Api\Gateways\GpApiConnector;
use GlobalPayments\Api\Entities\Reporting\SearchCriteria;
use GlobalPayments\Api\Mapping\GpApiMapping;
use GlobalPayments\Api\PaymentMethods\CreditCardData;
use GlobalPayments\Api\ServiceConfigs\Gateways\GpApiConfig;
use \GlobalPayments\Api\Utils\StringUtils;
use stdClass;

class MappingTest extends TestCase
{
     public function testMapResponseTest()
     {
         $rawJson = "{\"id\":\"TRN_BHZ1whvNJnMvB6dPwf3znwWTsPjCn0\",\"time_created\":\"2020-12-04T12:46:05.235Z\",\"type\":\"SALE\",\"status\":\"PREAUTHORIZED\",\"channel\":\"CNP\",\"capture_mode\":\"LATER\",\"amount\":\"1400\",\"currency\":\"USD\",\"country\":\"US\",\"merchant_id\":\"MER_c4c0df11039c48a9b63701adeaa296c3\",\"merchant_name\":\"Sandbox_merchant_2\",\"account_id\":\"TRA_6716058969854a48b33347043ff8225f\",\"account_name\":\"Transaction_Processing\",\"reference\":\"15fbcdd9-8626-4e29-aae8-050f823f995f\",\"payment_method\":{\"result\":\"00\",\"message\":\"[ test system ] AUTHORISED\",\"entry_mode\":\"ECOM\",\"card\":{\"brand\":\"VISA\",\"masked_number_last4\":\"XXXXXXXXXXXX5262\",\"authcode\":\"12345\",\"brand_reference\":\"PSkAnccWLNMTcRmm\",\"brand_time_created\":\"\",\"cvv_result\":\"MATCHED\"}},\"batch_id\":\"\",\"action\":{\"id\":\"ACT_BHZ1whvNJnMvB6dPwf3znwWTsPjCn0\",\"type\":\"PREAUTHORIZE\",\"time_created\":\"2020-12-04T12:46:05.235Z\",\"result_code\":\"SUCCESS\",\"app_id\":\"Uyq6PzRbkorv2D4RQGlldEtunEeGNZll\",\"app_name\":\"sample_app_CERT\"}}";
         $doc = json_decode($rawJson);
         $transaction = GpApiMapping::mapResponse($doc);

         $this->assertEquals($doc->id, $transaction->transactionId);
         $this->assertEquals(StringUtils::toAmount($doc->amount), $transaction->balanceAmount);
         $this->assertEquals($doc->time_created, $transaction->timestamp);
         $this->assertEquals($doc->status, $transaction->responseMessage);
         $this->assertEquals($doc->reference, $transaction->referenceNumber);
         $this->assertEquals('00', $transaction->responseCode);

         $doc->status = 'APPROVED';
         $doc->action->result_code = 'CAPTURED';
         $transactionWithCapturedResult = GpApiMapping::mapResponse($doc);
         $this->assertEquals('00', $transactionWithCapturedResult->responseCode);

         $doc->status = 'PARTIAL_APPROVAL';
         $doc->action->result_code = 'PARTIAL_CAPTURED';
         $transactionWithPartialApproval = GpApiMapping::mapResponse($doc);
         $this->assertEquals('10', $transactionWithPartialApproval->responseCode);

         $doc->status = 'APPROVED';
         $doc->action->result_code = 'SUCCESS';
         $doc->authorization_mode = 'PARTIAL';
         $doc->authorization_mode_result = null;
         $transactionWithConfiguredPartialAuth = GpApiMapping::mapResponse($doc);
         $this->assertEquals('PARTIAL', $transactionWithConfiguredPartialAuth->authorizationMode);
         $this->assertNull($transactionWithConfiguredPartialAuth->authorizationModeResult);
         $this->assertEquals('00', $transactionWithConfiguredPartialAuth->responseCode);

         $doc->status = 'CAPTURED';
         $doc->action->result_code = 'SUCCESS';
         $doc->authorization_mode = 'PARTIAL';
         $doc->authorization_mode_result = 'PARTIAL';
         $transactionWithPartialAuthResult = GpApiMapping::mapResponse($doc);
         $this->assertEquals('PARTIAL', $transactionWithPartialAuthResult->authorizationMode);
         $this->assertEquals('PARTIAL', $transactionWithPartialAuthResult->authorizationModeResult);
         $this->assertEquals('10', $transactionWithPartialAuthResult->responseCode);

         $doc->authorization_mode = null;
         $doc->authorization_mode_result = null;
         $doc->status = 'CAPTURED';
         $doc->action->result_code = 'DECLINED';
         $transactionWithDeclinedResult = GpApiMapping::mapResponse($doc);
         $this->assertEquals('DECLINED', $transactionWithDeclinedResult->responseCode);

         $doc->status = 'PENDING';
         $doc->action->result_code = null;
         $transactionPending = GpApiMapping::mapResponse($doc);
         $this->assertEquals('PENDING', $transactionPending->responseCode);

         if (!empty($transaction->batchSummary)) {
             $this->assertEquals($doc->batch_id, $transaction->batchSummary->sequenceNumber);
         }

         if (!empty($doc->payment_method)) {
             $paymentMethod = $doc->payment_method;
             $this->assertEquals($paymentMethod->result, $transaction->cardIssuerResponse->result);
             $this->assertEquals($paymentMethod->card->brand, $transaction->cardType);
             $this->assertEquals($paymentMethod->card->masked_number_last4, $transaction->cardLast4);
         }

        if (isset($doc->card)) {
            $card = $doc->card;
            $this->assertEquals($card->number, $transaction->cardNumber);
            $this->assertEquals($card->brand, $transaction->cardType);
            $this->assertEquals($card->expiry_month, $transaction->cardExpMonth);
            $this->assertEquals($card->expiry_year, $transaction->cardExpYear);
            $this->assertEquals($card->authcode, $transaction->authorizationCode);
        }
     }

     public function testMapCardPresentTrackDataResponse()
     {
         $doc = new stdClass();
         $doc->id = 'TRN_CP_123';
         $doc->time_created = '2024-01-15T10:00:00.000Z';
         $doc->type = 'SALE';
         $doc->status = 'APPROVED';
         $doc->channel = 'CP';
         $doc->amount = '100';
         $doc->currency = 'CAD';
         $doc->country = 'CA';
         $doc->account_name = 'ACCEO STP';
         $doc->reference = 'My-Sale-EMV-CHIP-1234345345';

         $doc->payment_method = new stdClass();
         $doc->payment_method->entry_mode = 'CHIP';
         $doc->payment_method->card = new stdClass();
         $doc->payment_method->card->funding = 'DEBIT';
         $doc->payment_method->card->track = '6ntnzvADzdWnrfh9QFEunPhmgGaH+kBgxREKJuhYeeWsSoBko6OBew==';
         $doc->payment_method->card->track_number = '2';
         $doc->payment_method->card->tag = '9F360202104F07A00000000310109F3901059F34035E03008407A00000000310109F0902008C9F1A0201249F270180950508C00080009F3704E45A368482023C009F2608B54ABF38939404209A032310259F02060000000002009F100706010A03A0A8045F2A0201249C01009F080200969F21031106059F3303E0B8C89F4005F000F0A0019F0F05B870BC98009F1E08000000001A0000039F0E0500000000009B02E8009F4104000000599F03060000000000009F0D05B850AC88009F0702FF805F28020124500B56697361204372656469745F3401019F3501229F0607A0000000031010';
         $doc->payment_method->card->masked_number_last4 = '1234';

         $doc->payment_method->encryption = new stdClass();
         $doc->payment_method->encryption->version = '05';
         $doc->payment_method->encryption->method = 'KSN';
         $doc->payment_method->encryption->info = '//89P4IAAKACpA==';
         $doc->payment_method->encryption->type = 'ASCII';

         $doc->action = new stdClass();
         $doc->action->id = 'ACT_CP_123';
         $doc->action->type = 'TRANSACTION_SINGLE';
         $doc->action->result_code = 'SUCCESS';

         $transaction = GpApiMapping::mapResponse($doc);

         $requestSnapshot = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $responseSnapshot = json_encode([
            'channel' => $transaction->channel ?? null,
            'entry_mode' => $transaction->cardDetails->entryMode ?? null,
            'funding' => $transaction->cardDetails->funding ?? null,
            'track' => $transaction->cardDetails->track ?? null,
            'track_number' => $transaction->cardDetails->trackNumber ?? null,
            'tag' => $transaction->cardDetails->tag ?? null,
            'encryption' => [
                'version' => $transaction->cardDetails->encryption->version ?? null,
                'method' => $transaction->cardDetails->encryption->method ?? null,
                'info' => $transaction->cardDetails->encryption->info ?? null,
                'type' => $transaction->cardDetails->encryption->type ?? null,
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $logLine = "CP mapping trace: channel=" . ($transaction->channel ?? 'null')
            . ", entryMode=" . ($transaction->cardDetails->entryMode ?? 'null')
            . ", funding=" . ($transaction->cardDetails->funding ?? 'null')
            . ", track=" . ($transaction->cardDetails->track ?? 'null')
            . ", trackNumber=" . ($transaction->cardDetails->trackNumber ?? 'null')
            . ", encryption=" . ($transaction->cardDetails->encryption->version ?? 'null')
            . "|" . ($transaction->cardDetails->encryption->method ?? 'null')
            . PHP_EOL
            . "REQUEST\n" . $requestSnapshot . "\n\nRESPONSE\n" . $responseSnapshot . PHP_EOL;
        error_log($logLine);

         $this->assertEquals('CP', $transaction->channel ?? null);
         $this->assertEquals('CHIP', $transaction->cardDetails->entryMode ?? null);
         $this->assertEquals('DEBIT', $transaction->cardDetails->funding ?? null);
         $this->assertEquals('6ntnzvADzdWnrfh9QFEunPhmgGaH+kBgxREKJuhYeeWsSoBko6OBew==', $transaction->cardDetails->track ?? null);
         $this->assertEquals('2', $transaction->cardDetails->trackNumber ?? null);
         $this->assertEquals('9F360202104F07A00000000310109F3901059F34035E03008407A00000000310109F0902008C9F1A0201249F270180950508C00080009F3704E45A368482023C009F2608B54ABF38939404209A032310259F02060000000002009F100706010A03A0A8045F2A0201249C01009F080200969F21031106059F3303E0B8C89F4005F000F0A0019F0F05B870BC98009F1E08000000001A0000039F0E0500000000009B02E8009F4104000000599F03060000000000009F0D05B850AC88009F0702FF805F28020124500B56697361204372656469745F3401019F3501229F0607A0000000031010', $transaction->cardDetails->tag ?? null);
         $this->assertEquals('05', $transaction->cardDetails->encryption?->version ?? null);
         $this->assertEquals('KSN', $transaction->cardDetails->encryption?->method ?? null);
         $this->assertEquals('//89P4IAAKACpA==', $transaction->cardDetails->encryption?->info ?? null);
         $this->assertEquals('ASCII', $transaction->cardDetails->encryption?->type ?? null);

         $docFallback = new stdClass();
         $docFallback->id = 'TRN_CP_123_FALLBACK';
         $docFallback->time_created = '2024-01-15T10:00:00.000Z';
         $docFallback->type = 'SALE';
         $docFallback->status = 'APPROVED';
         $docFallback->channel = 'CP';
         $docFallback->amount = '100';
         $docFallback->currency = 'CAD';
         $docFallback->country = 'CA';
         $docFallback->reference = 'My-Sale-EMV-CHIP-1234345345';

         $docFallback->payment_method = new stdClass();
         $docFallback->payment_method->card = new stdClass();
         $docFallback->payment_method->card->entry_mode = 'CHIP';
         $docFallback->payment_method->card->funding = 'DEBIT';
         $docFallback->payment_method->card->track = 'track-data';
         $docFallback->payment_method->card->track_number = '2';
         $docFallback->action = new stdClass();
         $docFallback->action->id = 'ACT_CP_123_FALLBACK';
         $docFallback->action->type = 'TRANSACTION_SINGLE';
         $docFallback->action->result_code = 'SUCCESS';

         $fallbackTransaction = GpApiMapping::mapResponse($docFallback);
         $this->assertEquals('CHIP', $fallbackTransaction->entryMode ?? null);
         $this->assertEquals('CHIP', $fallbackTransaction->cardDetails->entryMode ?? null);
     }

     public function testMapPayByLinkResponseUsesShippableValueAndFallbackPaymentMethods(): void
     {
         $response = new stdClass();
         $response->id = 'LNK_123';
         $response->status = 'ACTIVE';
         $response->type = 'PAYMENT';
         $response->usage_mode = 'SINGLE';
         $response->usage_limit = 1;
         $response->shippable = 'YES';
         $response->shipping_amount = '1.23';
         $response->allowed_payment_methods = ['CARD'];
         $response->transactions = new stdClass();
         $response->transactions->amount = '10.00';
         $response->transactions->currency = 'USD';
         $response->transactions->allowed_payment_methods = null;

         $mapped = GpApiMapping::mapPayByLinkResponse($response);

         $this->assertSame('YES', $mapped->isShippable);
         $this->assertSame('YES', $mapped->shippable);
         $this->assertSame(['CARD'], $mapped->allowedPaymentMethods);
     }

     public function testMapTransactionSummaryTest()
     {
         $rawJson = "{\"id\":\"TRN_TvY1QFXxQKtaFSjNaLnDVdo3PZ7ivz\",\"time_created\":\"2020-06-05T03:08:20.896Z\",\"time_last_updated\":\"\",\"status\":\"PREAUTHORIZED\",\"type\":\"SALE\",\"merchant_id\":\"MER_c4c0df11039c48a9b63701adeaa296c3\",\"merchant_name\":\"Sandbox_merchant_2\",\"account_id\":\"TRA_6716058969854a48b33347043ff8225f\",\"account_name\":\"Transaction_Processing\",\"channel\":\"CNP\",\"amount\":\"10000\",\"currency\":\"CAD\",\"reference\":\"My-TRANS-184398775\",\"description\":\"41e7877b-da90-4c5f-befe-7f024b96311e\",\"order_reference\":\"\",\"time_created_reference\":\"\",\"batch_id\":\"\",\"initiator\":\"\",\"country\":\"\",\"language\":\"\",\"ip_address\":\"97.107.232.5\",\"site_reference\":\"\",\"payment_method\":{\"result\":\"00\",\"message\":\"SUCCESS\",\"entry_mode\":\"ECOM\",\"name\":\"NAME NOT PROVIDED\",\"card\":{\"funding\":\"CREDIT\",\"brand\":\"VISA\",\"authcode\":\"12345\",\"brand_reference\":\"TQ76bJf7qzkC30U0\",\"masked_number_first6last4\":\"411111XXXXXX1111\",\"cvv_indicator\":\"PRESENT\",\"cvv_result\":\"MATCHED\",\"avs_address_result\":\"MATCHED\",\"avs_postal_code_result\":\"MATCHED\"}},\"action_create_id\":\"ACT_TvY1QFXxQKtaFSjNaLnDVdo3PZ7ivz\",\"parent_resource_id\":\"TRN_TvY1QFXxQKtaFSjNaLnDVdo3PZ7ivz\",\"action\":{\"id\":\"ACT_kLkU0qND7wyuW0Br76ZNyAnlPTjHsb\",\"type\":\"TRANSACTION_SINGLE\",\"time_created\":\"2020-11-24T15:43:43.990Z\",\"result_code\":\"SUCCESS\",\"app_id\":\"JF2GQpeCrOivkBGsTRiqkpkdKp67Gxi0\",\"app_name\":\"test_app\"}}";

         $doc = json_decode($rawJson);

         $transactionSummary = GpApiMapping::mapTransactionSummary($doc);

        $this->assertEquals($doc->id, $transactionSummary->transactionId);
        $this->assertEquals(new \DateTime($doc->time_created), $transactionSummary->transactionDate);
        $this->assertEquals($doc->status, $transactionSummary->transactionStatus);
        $this->assertEquals($doc->type, $transactionSummary->transactionType);
        $this->assertEquals($doc->channel, $transactionSummary->channel);
        $this->assertEquals(StringUtils::toAmount($doc->amount), $transactionSummary->amount);
        $this->assertEquals($doc->currency, $transactionSummary->currency);
        $this->assertEquals($doc->reference, $transactionSummary->referenceNumber);
        $this->assertEquals($doc->reference, $transactionSummary->clientTransactionId);
        $this->assertEquals($doc->batch_id, $transactionSummary->batchSequenceNumber);
        $this->assertEquals($doc->country, $transactionSummary->country);
        $this->assertEquals($doc->parent_resource_id, $transactionSummary->originalTransactionId);

        if (isset($doc->payment_method)) {
            $paymentMethod = $doc->payment_method;
            $this->assertEquals($paymentMethod->message, $transactionSummary->gatewayResponseMessage);
            $this->assertEquals($paymentMethod->entry_mode, $transactionSummary->entryMode);
            $this->assertEquals($paymentMethod->name, $transactionSummary->cardHolderName);

            if (isset($paymentMethod->card)) {
                $card = $paymentMethod->card;
                $this->assertEquals($card->brand, $transactionSummary->cardType);
                $this->assertEquals($card->authcode, $transactionSummary->authCode);
                $this->assertEquals($card->brand_reference, $transactionSummary->brandReference);
                if (!empty($card->arn)) {
                    $this->assertEquals($card->arn, $transactionSummary->aquirerReferenceNumber);
                }
                $this->assertEquals($card->masked_number_first6last4, $transactionSummary->maskedCardNumber);
            }
        }
     }

     public function testMapTransactionSummaryTest_FromObject()
     {
         $obj = new stdClass();
         $obj->id = "TRN_TvY1QFXxQKtaFSjNaLnDVdo3PZ7ivz";
         $obj->time_created = (new \DateTime())->format('Y-m-d H:i:s');
         $obj->status = "PREAUTHORIZED";
         $obj->type = "SALE";
         $obj->channel = "CNP";
         $obj->amount = "10000";
         $obj->currency = "USD";
         $obj->reference = "My-TRANS-184398775";
         $obj->batch_id = "BATCH_123456";
         $obj->country = "US";
         $obj->parent_resource_id = "PARENT_456123";
         $obj->payment_method = new stdClass();
         $obj->payment_method->message = "SUCCESS";
         $obj->payment_method->entry_mode = "ECOM";
         $obj->payment_method->name = "James Mason";
         $obj->payment_method->card = new stdClass();
         $obj->payment_method->card->brand = "VISA";
         $obj->payment_method->card->authcode = "12345";
         $obj->payment_method->card->brand_reference = "TQ76bJf7qzkC30U0";
         $obj->payment_method->card->arn = "ARN_123456798";
         $obj->payment_method->card->masked_number_first6last4 = "411111XXXXXX1111";

         $rawJson = json_encode($obj);

         $transactionSummary = GpApiMapping::mapTransactionSummary(json_decode($rawJson));

         $this->assertEquals($obj->id, $transactionSummary->transactionId);
         $this->assertEquals(new \DateTime($obj->time_created), $transactionSummary->transactionDate);
         $this->assertEquals($obj->status, $transactionSummary->transactionStatus);
         $this->assertEquals($obj->type, $transactionSummary->transactionType);
         $this->assertEquals($obj->channel, $transactionSummary->channel);
         $this->assertEquals(StringUtils::toAmount($obj->amount), $transactionSummary->amount);
         $this->assertEquals($obj->currency, $transactionSummary->currency);
         $this->assertEquals($obj->reference, $transactionSummary->referenceNumber);
         $this->assertEquals($obj->reference, $transactionSummary->clientTransactionId);
         $this->assertEquals($obj->batch_id, $transactionSummary->batchSequenceNumber);
         $this->assertEquals($obj->country, $transactionSummary->country);
         $this->assertEquals($obj->parent_resource_id, $transactionSummary->originalTransactionId);

         if (isset($obj->payment_method)) {
             $paymentMethod = $obj->payment_method;
             $this->assertEquals($paymentMethod->message, $transactionSummary->gatewayResponseMessage);
             $this->assertEquals($paymentMethod->entry_mode, $transactionSummary->entryMode);
             $this->assertEquals($paymentMethod->name, $transactionSummary->cardHolderName);

             if (isset($paymentMethod->card)) {
                 $card = $paymentMethod->card;
                 $this->assertEquals($card->brand, $transactionSummary->cardType);
                 $this->assertEquals($card->authcode, $transactionSummary->authCode);
                 $this->assertEquals($card->brand_reference, $transactionSummary->brandReference);
                 $this->assertEquals($card->arn, $transactionSummary->aquirerReferenceNumber);
                 $this->assertEquals($card->masked_number_first6last4, $transactionSummary->maskedCardNumber);
             }
         }
     }

    public function testMapDepositSummaryTest()
    {
        $rawJson = "{\"id\":\"DEP_2342423423\",\"time_created\":\"2020-11-21\",\"status\":\"FUNDED\",\"funding_type\":\"CREDIT\",\"amount\":\"11400\",\"currency\":\"USD\",\"aggregation_model\":\"H-By Date\",\"bank_transfer\":{\"masked_account_number_last4\":\"XXXXXX9999\",\"bank\":{\"code\":\"XXXXX0001\"}},\"system\":{\"mid\":\"101023947262\",\"hierarchy\":\"055-70-024-011-019\",\"name\":\"XYZ LTD.\",\"dba\":\"XYZ Group\"},\"sales\":{\"count\":4,\"amount\":\"12400\"},\"refunds\":{\"count\":1,\"amount\":\"-1000\"},\"discounts\":{\"count\":0,\"amount\":\"\"},\"tax\":{\"count\":0,\"amount\":\"\"},\"disputes\":{\"chargebacks\":{\"count\":0,\"amount\":\"\"},\"reversals\":{\"count\":0,\"amount\":\"\"}},\"fees\":{\"amount\":\"\"},\"action\":{\"id\":\"ACT_TWdmMMOBZ91iQX1DcvxYermuVJ6E6h\",\"type\":\"DEPOSIT_SINGLE\",\"time_created\":\"2020-11-24T18:43:43.370Z\",\"result_code\":\"SUCCESS\",\"app_id\":\"JF2GQpeCrOivkBGsTRiqkpkdKp67Gxi0\",\"app_name\":\"test_app\"}}";
        $doc = json_decode($rawJson);

        $depositSummary = GpApiMapping::mapDepositSummary($doc);

        $this->assertEquals($doc->id, $depositSummary->depositId);
        $this->assertEquals(new \DateTime($doc->time_created), $depositSummary->depositDate);
        $this->assertEquals($doc->status, $depositSummary->status);
        $this->assertEquals($doc->funding_type, $depositSummary->type);
        $this->assertEquals(StringUtils::toAmount($doc->amount), $depositSummary->amount);
        $this->assertEquals($doc->currency, $depositSummary->currency);

        if (isset($doc->system)) {
            $system = $doc->system;
            $this->assertEquals($system->mid, $depositSummary->merchantId);
            $this->assertEquals($system->hierarchy, $depositSummary->merchantHierarchy);
            $this->assertEquals($system->name, $depositSummary->merchantName);
            $this->assertEquals($system->dba, $depositSummary->merchantDbaName);
        }

        if (isset($doc->sales)) {
            $this->assertEquals($doc->sales->count, $depositSummary->salesTotalCount);
            $this->assertEquals(StringUtils::toAmount($doc->sales->amount), $depositSummary->salesTotalAmount);
        }

        if (isset($doc->refunds)) {
            $this->assertEquals($doc->refunds->count, $depositSummary->refundsTotalCount);
            $this->assertEquals(StringUtils::toAmount($doc->refunds->amount), $depositSummary->refundsTotalAmount);
        }

        if (isset($doc->disputes)) {
            $disputes = $doc->disputes;
            $this->assertEquals($disputes->chargebacks->count, $depositSummary->chargebackTotalCount);
            $this->assertEquals(StringUtils::toAmount($disputes->chargebacks->amount), $depositSummary->chargebackTotalAmount);

            $this->assertEquals($disputes->reversals->count, $depositSummary->adjustmentTotalCount);
            $this->assertEquals(StringUtils::toAmount($disputes->reversals->amount), $depositSummary->adjustmentTotalAmount);
        }

        $this->assertEquals(StringUtils::toAmount($doc->fees->amount), $depositSummary->feesTotalAmount);
    }

    public function testMapDisputeSummaryTest()
    {
        $rawJson = "{\"id\":\"DIS_SAND_abcd1234\",\"time_created\":\"2020-11-12T18:50:39.721Z\",\"merchant_id\":\"MER_62251730c5574bbcb268191b5f315de8\",\"merchant_name\":\"TEST MERCHANT\",\"account_id\":\"DIA_882c832d13e04185bb6e213d6303ed98\",\"account_name\":\"testdispute\",\"status\":\"WITH_MERCHANT\",\"status_time_created\":\"2020-11-14T18:50:39.721Z\",\"stage\":\"RETRIEVAL\",\"stage_time_created\":\"2020-11-17T18:50:39.722Z\",\"amount\":\"1000\",\"currency\":\"USD\",\"payer_amount\":\"1000\",\"payer_currency\":\"USD\",\"merchant_amount\":\"1000\",\"merchant_currency\":\"USD\",\"reason_code\":\"104\",\"reason_description\":\"Other Fraud-Card Absent Environment\",\"time_to_respond_by\":\"2020-11-29T18:50:39.722Z\",\"result\":\"PENDING\",\"investigator_comment\":\"WITH_MERCHANT RETRIEVAL PENDING 1000 USD 1000 USD\",\"system\":{\"mid\":\"627384967\",\"hierarchy\":\"111-23-099-001-001\",\"name\":\"ABC INC.\"},\"last_adjustment_amount\":\"\",\"last_adjustment_currency\":\"\",\"last_adjustment_funding\":\"\",\"last_adjustment_time_created\":\"2020-11-20T18:50:39.722Z\",\"net_financial_amount\":\"\",\"net_financial_currency\":\"\",\"net_financial_funding\":\"\",\"payment_method_provider\":[{\"comment\":\"issuer comments 34523\",\"reference\":\"issuer-reference-0001\",\"documents\":[{\"id\":\"DOC_MyEvidence_234234AVCDE-1\"}]}],\"transaction\":{\"time_created\":\"2020-10-05T18:50:39.726Z\",\"type\":\"SALE\",\"amount\":\"1000\",\"currency\":\"USD\",\"reference\":\"my-trans-AAA1\",\"remarks\":\"my-trans-AAA1\",\"provider\":{\"payment_method\":{\"card\":{\"number\":\"424242xxxxxx4242\",\"arn\":\"834523482349123\",\"brand\":\"VISA\",\"authcode\":\"234AB\",\"brand_reference\":\"23423421342323A\"}}}},\"documents\":[],\"action\":{\"id\":\"ACT_5blBTHnIs4aOCIvGwG7KizYUpsGI0g\",\"type\":\"DISPUTE_SINGLE\",\"time_created\":\"2020-11-24T18:50:39.925Z\",\"result_code\":\"SUCCESS\",\"app_id\":\"JF2GQpeCrOivkBGsTRiqkpkdKp67Gxi0\",\"app_name\":\"test_app\"}}";
        $doc = json_decode($rawJson);

        $disputeSummary = GpApiMapping::mapDisputeSummary($doc);

        $this->assertEquals($doc->id, $disputeSummary->caseId);
        $this->assertEquals(new \DateTime($doc->time_created), $disputeSummary->caseIdTime);
        $this->assertEquals($doc->status, $disputeSummary->caseStatus);
        $this->assertEquals(new \DateTime($doc->status_time_created), $disputeSummary->statusTimeCreated);
        $this->assertEquals($doc->stage, $disputeSummary->caseStage);
        $this->assertEquals(StringUtils::toAmount($doc->amount), $disputeSummary->caseAmount);
        $this->assertEquals($doc->currency, $disputeSummary->caseCurrency);

        if (isset($doc->system)) {
            $system = $doc->system;
            $this->assertEquals($system->mid, $disputeSummary->caseMerchantId);
            $this->assertEquals($system->hierarchy, $disputeSummary->merchantHierarchy);
        }

        if (isset($doc->payment_method->card)) {
            $card = $doc->payment_method;
            $this->assertEquals($card->number, $disputeSummary->transactionMaskedCardNumber);
            $this->assertEquals($card->arn, $disputeSummary->transactionARN);
            $this->assertEquals($card->brand, $disputeSummary->transactionCardType);
        }
        if (!empty($doc->transaction->provider->payment_method->card)) {
            $card = $doc->transaction->provider->payment_method->card;
            $this->assertEquals($card->number, $disputeSummary->transactionMaskedCardNumber);
            $this->assertEquals($card->arn, $disputeSummary->transactionARN);
            $this->assertEquals($card->brand, $disputeSummary->transactionCardType);
            $this->assertEquals($card->authcode, $disputeSummary->transactionAuthCode);
            $this->assertEquals($card->brand_reference, $disputeSummary->transactionBrandReference);
        }

        $this->assertEquals($doc->reason_code, $disputeSummary->reasonCode);
        $this->assertEquals($doc->reason_description, $disputeSummary->reason);
        $this->assertEquals(new \DateTime($doc->time_to_respond_by), $disputeSummary->respondByDate);
        $this->assertEquals($doc->result, $disputeSummary->result);
        $this->assertEquals(StringUtils::toAmount($doc->last_adjustment_amount), $disputeSummary->lastAdjustmentAmount);
        $this->assertEquals($doc->last_adjustment_currency, $disputeSummary->lastAdjustmentCurrency);
        $this->assertEquals($doc->last_adjustment_funding, $disputeSummary->lastAdjustmentFunding);
    }

    public function testDisputeSearchRequestIncludesAcquirerCodeAndOrderReferenceFilters()
    {
        $builder = new TransactionReportBuilder(ReportType::FIND_DISPUTES_PAGED);
        $builder->withPaging(1, 10);
        $builder->where(SearchCriteria::ACQUIRER_CODE, 'ACQ-12345');
        $builder->where(SearchCriteria::ORDER_ID, 'ORD-98765');

        $config = new stdClass();
        $config->accessTokenInfo = new stdClass();
        $config->accessTokenInfo->dataAccountName = 'test-account';
        $config->accessTokenInfo->dataAccountID = 'account-1';

        $request = (new GpApiReportRequestBuilder())->buildRequest($builder, $config);

        $this->assertSame('ACQ-12345', $request->queryParams['acquirer_code']);
        $this->assertSame('ORD-98765', $request->queryParams['order.reference']);
    }

    public function testMapDisputeSummaryIncludesTopLevelContextAndNestedOrderReference()
    {
        $rawJson = '{"id":"DIS_SAND_abcd1234","time_created":"2020-11-12T18:50:39.721Z","merchant_id":"MER_001","merchant_name":"Test Merchant","account_id":"ACC_001","account_name":"Test Account","status":"WITH_MERCHANT","status_time_created":"2020-11-14T18:50:39.721Z","stage":"RETRIEVAL","stage_time_created":"2020-11-17T18:50:39.722Z","amount":"1000","currency":"USD","payer_amount":"1000","payer_currency":"USD","merchant_amount":"900","merchant_currency":"USD","net_financial_amount":"100","net_financial_currency":"USD","net_financial_funding":"CREDIT","reason_code":"104","reason_description":"Other Fraud-Card Absent Environment","result":"PENDING","funding_type":"CREDIT","acquirer_code":"ACQ-123","system":{"mid":"627384967","hierarchy":"111-23-099-001-001","name":"ABC INC.","tid":"TID-99","dba":"ABC DBA"},"transaction":{"time_created":"2020-10-05T18:50:39.726Z","type":"SALE","amount":"1000","currency":"USD","reference":"my-trans-AAA1","remarks":"my-trans-AAA1","order":{"reference":"ORD-555"},"provider":{"payment_method":{"card":{"number":"424242xxxxxx4242","arn":"834523482349123","brand":"VISA","authcode":"234AB","brand_reference":"23423421342323A"}}}}}' ;
        $doc = json_decode($rawJson);

        $disputeSummary = GpApiMapping::mapDisputeSummary($doc);

        $this->assertSame('MER_001', $disputeSummary->merchantId);
        $this->assertSame('Test Merchant', $disputeSummary->merchantName);
        $this->assertSame('ACC_001', $disputeSummary->accountId);
        $this->assertSame('Test Account', $disputeSummary->accountName);
        $this->assertSame('ACQ-123', $disputeSummary->acquirerCode);
        $this->assertSame('TID-99', $disputeSummary->systemTid);
        $this->assertSame('TID-99', $disputeSummary->merchantDeviceIdentifier);
        $this->assertSame('ABC DBA', $disputeSummary->systemDba);
        $this->assertSame('ORD-555', $disputeSummary->transactionOrderReference);
        $this->assertEquals(9.0, $disputeSummary->merchantAmount);
        $this->assertSame('USD', $disputeSummary->merchantCurrency);
        $this->assertEquals(1.0, $disputeSummary->netFinancialAmount);
        $this->assertSame('USD', $disputeSummary->netFinancialCurrency);
        $this->assertSame('CREDIT', $disputeSummary->netFinancialFunding);
    }

    public function testMapDisputeSummaryWithoutSystemPreservesZeroValuesAndInitializesNullableFields()
    {
        $rawJson = '{"id":"DIS_SAND_zero_case","time_created":"2020-11-12T18:50:39.721Z","merchant_id":"MER_001","merchant_name":"Test Merchant","account_id":"ACC_001","account_name":"Test Account","status":"WITH_MERCHANT","status_time_created":"2020-11-14T18:50:39.721Z","stage":"RETRIEVAL","stage_time_created":"2020-11-17T18:50:39.722Z","amount":"1000","currency":"USD","payer_amount":"0","payer_currency":"USD","merchant_amount":"0","merchant_currency":"USD","net_financial_amount":"0","net_financial_currency":"USD","net_financial_funding":"CREDIT","reason_code":"104","reason_description":"Other Fraud-Card Absent Environment","result":"PENDING","funding_type":"CREDIT"}';
        $doc = json_decode($rawJson);

        $disputeSummary = GpApiMapping::mapDisputeSummary($doc);

        $this->assertSame('MER_001', $disputeSummary->caseMerchantId);
        $this->assertSame('MER_001', $disputeSummary->merchantId);
        $this->assertSame('Test Merchant', $disputeSummary->merchantName);
        $this->assertNull($disputeSummary->merchantHierarchy);
        $this->assertNull($disputeSummary->merchantDbaName);
        $this->assertNull($disputeSummary->merchantDeviceIdentifier);
        $this->assertSame(0.0, $disputeSummary->merchantAmount);
        $this->assertSame(0.0, $disputeSummary->netFinancialAmount);
        $this->assertSame('USD', $disputeSummary->merchantCurrency);
        $this->assertSame('USD', $disputeSummary->netFinancialCurrency);
    }

    public function testMapResponseAPMNormalizesRedirectUrlPathAndPreservesQueryAndFragment()
    {
        $response = $this->createApmResponse("https://example.com//checkout///redirect?token=abc#step");

        $transaction = GpApiMapping::mapResponseAPM($response);

        $this->assertEquals(
            "https://example.com/checkout/redirect?token=abc#step",
            $transaction->alternativePaymentResponse->redirectUrl
        );
    }

    public function testMapResponseAPMReturnsNullRedirectUrlWhenRedirectUrlIsNotAString()
    {
        $response = $this->createApmResponse(123);

        $transaction = GpApiMapping::mapResponseAPM($response);

        $this->assertNull($transaction->alternativePaymentResponse->redirectUrl);
    }

    public function testMapResponseAPMPreservesOriginalRedirectUrlWhenSchemeOrHostIsMissing()
    {
        $response = $this->createApmResponse('/checkout//redirect?token=abc#step');

        $transaction = GpApiMapping::mapResponseAPM($response);

        $this->assertEquals(
            '/checkout//redirect?token=abc#step',
            $transaction->alternativePaymentResponse->redirectUrl
        );
    }

    public function testMapResponseAPMPreservesOriginalRedirectUrlWhenUrlCannotBeParsed()
    {
        $response = $this->createApmResponse("https://example.com:bad-port//redirect?token=abc#step");

        $transaction = GpApiMapping::mapResponseAPM($response);

        $this->assertEquals(
            "https://example.com:bad-port//redirect?token=abc#step",
            $transaction->alternativePaymentResponse->redirectUrl
        );
    }

    public function testDccLookupRequestIncludesTransactionTypeAndFullPaymentMethod()
    {
        $card = new CreditCardData();
        $card->number = '4006097467207025';
        $card->expMonth = '05';
        $card->expYear = '2025';
        $card->cardHolderName = 'James Mason';

        $config = new GpApiConfig();
        $config->channel = Channel::CardNotPresent;
        $config->country = 'US';
        $config->accessTokenInfo = new AccessTokenInfo();
        $config->accessTokenInfo->transactionProcessingAccountName = 'dcc';

        $builder = $card->getDccRate(DccRateType::REFUND)
            ->withAmount(100)
            ->withCurrency('USD')
            ->withClientTransactionId('becf9f3e-4d33-459c-8ed2-0c4affc9555e');

        $request = (new GpApiAuthorizationRequestBuilder())->buildRequest($builder, $config);

        $this->assertSame('/currency-conversions', $request->endpoint);
        $this->assertSame('POST', $request->httpVerb);
        $this->assertSame('dcc', $request->requestBody['account_name']);
        $this->assertSame('REFUND', $request->requestBody['transaction_type']);
        $this->assertSame('CNP', $request->requestBody['channel']);
        $this->assertSame('10000', $request->requestBody['amount']);
        $this->assertSame('USD', $request->requestBody['currency']);
        $this->assertSame('US', $request->requestBody['country']);
        $this->assertSame('becf9f3e-4d33-459c-8ed2-0c4affc9555e', $request->requestBody['reference']);
        $this->assertSame('James Mason', $request->requestBody['payment_method']->name);
        $this->assertSame('ECOM', $request->requestBody['payment_method']->entry_mode);
        $this->assertSame('4006097467207025', $request->requestBody['payment_method']->card->number);
        $this->assertSame('05', $request->requestBody['payment_method']->card->expiry_month);
        $this->assertSame('25', $request->requestBody['payment_method']->card->expiry_year);
    }

    public function testMapDccLookupResponseIncludesExpandedFields()
    {
        $rawJson = '{"id":"TRN_uzFr7t4VOqxdLDI44hHmXIjHtOOE8d","time_created":"2021-05-03T21:23:39.718Z","model":"FROM_TRANSACTION_CURRENCY","status":"AVAILABLE","country":"US","transaction_type":"SALE","channel":"CNP","amount":"11099","currency":"USD","minor_units":"2","formatted_amount":"105.55","exchange_rate":"1.8117","payer_amount":"223665","payer_currency":"AUD","margin_rate_percentage":"03.7500","exchange_rate_source":"REUTERS WHOLESALE INTERBANK","exchange_rate_time_created":"2018-08-20T11:18","commission_percentage":"00.0000","merchant_id":"MER_c4c0df11039c48a9b63701adeaa296c3","merchant_name":"Sandbox_merchant_2","account_id":"TRA_86920f927028745yt34d077d88beb29b","account_name":"transaction_processing","reference":"becf9f3e-4d33-459c-8ed2-0c4affc9555e","payment_method":{"name":"James Mason","result":"00","message":"Successful","entry_mode":"ECOM","card":{"masked_number_last4":"XXXXXXXXXXXX7025","brand":"VISA"}},"action":{"id":"ACT_uzFr7t4VOqxdLDI44hHmXIjHtOOE8d","type":"RATE_LOOKUP","time_created":"2021-05-03T21:23:39.718Z","result_code":"SUCCESS","app_id":"4gPqnGBkppGYvoE5UX9EWQlotTxGUDbs","app_name":"sample_app"}}';
        $transaction = GpApiMapping::mapResponse(json_decode($rawJson));

        $this->assertSame('SALE', $transaction->originalTransactionType);
        $this->assertSame('US', $transaction->country);
        $this->assertSame('CNP', $transaction->channel);
        $this->assertSame('MER_c4c0df11039c48a9b63701adeaa296c3', $transaction->merchantId);
        $this->assertSame('Sandbox_merchant_2', $transaction->merchantName);
        $this->assertSame('TRA_86920f927028745yt34d077d88beb29b', $transaction->accountId);
        $this->assertSame('transaction_processing', $transaction->accountName);
        $this->assertNotNull($transaction->action);
        $this->assertSame('RATE_LOOKUP', $transaction->action->type);
        $this->assertNotNull($transaction->dccRateData);
        $this->assertSame('FROM_TRANSACTION_CURRENCY', $transaction->dccRateData->model);
        $this->assertSame('AVAILABLE', $transaction->dccRateData->status);
        $this->assertSame('SALE', $transaction->dccRateData->transactionType);
        $this->assertSame('US', $transaction->dccRateData->country);
        $this->assertSame('CNP', $transaction->dccRateData->channel);
        $this->assertSame('2', $transaction->dccRateData->minorUnits);
        $this->assertSame('105.55', $transaction->dccRateData->formattedAmount);
        $this->assertSame('00', $transaction->dccRateData->paymentMethodResult);
        $this->assertSame('Successful', $transaction->dccRateData->paymentMethodMessage);
        $this->assertSame('ECOM', $transaction->dccRateData->paymentMethodEntryMode);
        $this->assertSame('James Mason', $transaction->dccRateData->paymentMethodName);
        $this->assertSame('VISA', $transaction->dccRateData->cardDetails->brand);
        $this->assertSame('XXXXXXXXXXXX7025', $transaction->dccRateData->cardDetails->maskedNumberLast4);
        $this->assertSame('transaction_processing', $transaction->dccRateData->accountName);
        $this->assertSame('becf9f3e-4d33-459c-8ed2-0c4affc9555e', $transaction->dccRateData->reference);
        $this->assertSame('RATE_LOOKUP', $transaction->dccRateData->action->type);
    }

    public function testDccBinRangesRequestIncludesSupportedQueryFields()
    {
        $builder = new TransactionReportBuilder(ReportType::FIND_DCC_BIN_RANGES);
        $builder->where(SearchCriteria::ACCOUNT_NAME, 'GPECOM_DCC_BIN_Download')
            ->andWith(SearchCriteria::COUNTRY, 'US')
            ->andWith(SearchCriteria::MERCHANT_CURRENCY, 'USD')
            ->andWith(SearchCriteria::PAYER_CURRENCY, ['EUR', 'GBP'])
            ->andWith(SearchCriteria::TIME_LAST_RECEIVED, '2022-04-11')
            ->andWith(SearchCriteria::LAST_INDEX, 40);

        $request = (new GpApiReportRequestBuilder())->buildRequest($builder, new stdClass());

        $this->assertSame('/currency-conversions/dcc-bin-ranges', $request->endpoint);
        $this->assertSame('GET', $request->httpVerb);
        $this->assertSame('GPECOM_DCC_BIN_Download', $request->queryParams['account_name']);
        $this->assertSame('US', $request->queryParams['country']);
        $this->assertSame('USD', $request->queryParams['merchant_currency']);
        $this->assertSame(['EUR', 'GBP'], $request->queryParams['payer_currency']);
        $this->assertSame('2022-04-11', $request->queryParams['time_last_received']);
        $this->assertSame(40, $request->queryParams['last_index']);
    }

    public function testMapDccBinRangesResponseIncludesFilterRangesAndAction()
    {
        $rawJson = '{"time_created":"2022-04-11T13:29:10.596Z","is_last_page":"NO","time_retrieved":"2022-04-11","current_index":40,"current_page_size":20,"merchant_id":"MER_c4c0df11039c48a9b63701adeaa296c3","merchant_name":"Sandbox_merchant_2","account_id":"TRA_d9eea42b1f30482cae161c732d837ed6","account_name":"Transaction_Processing","filter":{"country":"US","merchant_currency":"USD","payer_currency":["EUR","GBP"]},"paging":{},"dcc_bin_ranges":[{"low_prefix_number":"2222420010","high_prefix_number":"2222420269","status":"ACTIVE"}],"action":{"id":"ACT_Kq7jZogQ5mRsY4yvwXguw3iizKGUdI","type":"DCC_BIN_RANGE_LIST","time_created":"2022-04-11T17:48:14.215Z","result_code":"SUCCESS","app_id":"","app_name":"DCCPP"}}';
        $summary = GpApiMapping::mapReportResponse(json_decode($rawJson), ReportType::FIND_DCC_BIN_RANGES);

        $this->assertSame('2022-04-11T13:29:10.596Z', $summary->timeCreated);
        $this->assertSame('NO', $summary->isLastPage);
        $this->assertSame('2022-04-11', $summary->timeRetrieved);
        $this->assertSame(40, $summary->currentIndex);
        $this->assertSame(20, $summary->currentPageSize);
        $this->assertSame('MER_c4c0df11039c48a9b63701adeaa296c3', $summary->merchantId);
        $this->assertSame('Sandbox_merchant_2', $summary->merchantName);
        $this->assertSame('TRA_d9eea42b1f30482cae161c732d837ed6', $summary->accountId);
        $this->assertSame('Transaction_Processing', $summary->accountName);
        $this->assertSame('US', $summary->filter->country);
        $this->assertSame('USD', $summary->filter->merchantCurrency);
        $this->assertSame(['EUR', 'GBP'], $summary->filter->payerCurrency);
        $this->assertCount(1, $summary->result);
        $this->assertSame('2222420010', $summary->result[0]->lowPrefixNumber);
        $this->assertSame('2222420269', $summary->result[0]->highPrefixNumber);
        $this->assertSame('ACTIVE', $summary->result[0]->status);
        $this->assertNotNull($summary->action);
        $this->assertSame('DCC_BIN_RANGE_LIST', $summary->action->type);
    }

    public function testGpApiGatewayExceptionIncludesStructuredErrorFieldsAndHeaders()
    {
        $config = new GpApiConfig();
        $config->environment = Environment::TEST;
        $config->accessTokenInfo = new AccessTokenInfo();
        $config->accessTokenInfo->accessToken = 'token';

        $connector = new class($config) extends GpApiConnector {
            protected function sendRequest($verb, $endpoint, $data = null, ?array $queryStringParams = null)
            {
                $response = new GatewayResponse();
                $response->statusCode = 400;
                $response->header = "HTTP/1.1 400 Bad Request\r\nContent-Type: application/json\r\nX-GP-Version: 2021-03-22\r\n\r\n";
                $response->rawResponse = '{"error_code":"MANDATORY_DATA_MISSING","detailed_error_code":"40005","detailed_error_description":"Request expects the following fields : amount"}';

                return $response;
            }
        };
        $connector->serviceUrl = 'https://apis.sandbox.globalpay.com/ucp';

        $exceptionCaught = false;

        try {
            $connector->doTransaction('POST', GpApiRequest::DCC_ENDPOINT, ['currency' => 'USD']);
        } catch (GatewayException $e) {
            $exceptionCaught = true;
            $this->assertSame('MANDATORY_DATA_MISSING', $e->errorCode);
            $this->assertSame('40005', $e->detailedErrorCode);
            $this->assertSame('Request expects the following fields : amount', $e->detailedErrorDescription);
            $this->assertSame(400, $e->httpStatusCode);
            $this->assertSame('2021-03-22', $e->responseHeaders['x-gp-version']);
            $this->assertSame('application/json', $e->responseHeaders['content-type']);
        } finally {
            $this->assertTrue($exceptionCaught);
        }
    }

    public function testBuildQueryStringUsesRepeatedKeysForArrayValues(): void
    {
        $gateway = new class extends \GlobalPayments\Api\Gateways\Gateway {
            public function __construct()
            {
                parent::__construct('application/json');
            }

            public function buildQueryStringForTest(array $query): string
            {
                return $this->buildQueryString($query);
            }
        };

        $this->assertSame('?payer_currency=EUR&payer_currency=GBP', $gateway->buildQueryStringForTest([
            'payer_currency' => ['EUR', 'GBP'],
        ]));
        $this->assertSame('?include_inactive=0&flag=1', $gateway->buildQueryStringForTest([
            'include_inactive' => false,
            'flag' => true,
        ]));
    }

    /**
     * @param mixed $redirectUrl
     * @return stdClass
     */
    private function createApmResponse(mixed $redirectUrl): stdClass
    {
        $response = new stdClass();
        $response->id = 'TRN_TEST_REDIRECT';
        $response->status = 'PREAUTHORIZED';
        $response->amount = '';
        $response->type = 'SALE';
        $response->action = (object) [
            'result_code' => 'SUCCESS',
            'type' => 'PREAUTHORIZE',
        ];
        $response->payment_method = (object) [
            'result' => '00',
            'redirect_url' => $redirectUrl,
            'apm' => (object) [
                'provider' => 'ERATY',
            ],
        ];

        return $response;
    }
}