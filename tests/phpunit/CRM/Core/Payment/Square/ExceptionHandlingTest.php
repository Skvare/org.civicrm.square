<?php

require_once __DIR__ . '/SquareUnitTestCase.php';

use Square\Types\Error;
use Square\Exceptions\SquareApiException;
use Square\Exceptions\SquareException;
use Square\Payments\PaymentsClient;
use Square\Cards\CardsClient;
use Civi\Payment\Exception\PaymentProcessorException;

/**
 * Translation of Square SDK exceptions into CRM_Core_Exception.
 *
 * Plus the human-friendly card-decline messages for payments and cards on file.
 */
class CRM_Core_Payment_Square_ExceptionHandlingTest extends CRM_Core_Payment_Square_SquareUnitTestCase {

  private function apiException(int $statusCode, array $errors): SquareApiException {
    return new SquareApiException('API request failed', $statusCode, json_encode(['errors' => $errors]));
  }

  public function testSquareApiErrorFormatsHttpCodeAndErrorDetails(): void {
    $exception = $this->apiException(400, [
      [
        'category' => 'INVALID_REQUEST_ERROR',
        'code' => 'VALUE_TOO_LONG',
        'detail' => 'idempotency_key must not be greater than 45 length',
      ],
    ]);

    $result = (new CRM_Square_Gateway($this->processorConfig()))->apiError($exception);

    $this->assertInstanceOf(CRM_Core_Exception::class, $result);
    $this->assertStringContainsString('Square API returned HTTP 400.', $result->getMessage());
    $this->assertStringContainsString('VALUE_TOO_LONG: idempotency_key must not be greater than 45 length', $result->getMessage());
  }

  public function testSquareApiErrorJoinsMultipleErrors(): void {
    $exception = $this->apiException(400, [
      ['category' => 'INVALID_REQUEST_ERROR', 'code' => 'BAD_REQUEST', 'detail' => 'first problem'],
      ['category' => 'INVALID_REQUEST_ERROR', 'code' => 'ALSO_BAD', 'detail' => 'second problem'],
    ]);

    $message = (new CRM_Square_Gateway($this->processorConfig()))->apiError($exception)->getMessage();

    $this->assertStringContainsString('BAD_REQUEST: first problem', $message);
    $this->assertStringContainsString('ALSO_BAD: second problem', $message);
  }

  /**
   * @dataProvider checkoutCardErrorProvider
   */
  public function testCardDeclineUsesCorePaymentFailureException(string $entryPoint, string $code, string $message): void {
    $paymentsMock = $this->createMock(PaymentsClient::class);
    $exception = $this->apiException(400, [
      [
        'category' => 'PAYMENT_METHOD_ERROR',
        'code' => $code,
        'detail' => "Authorization error: '{$code}'",
      ],
    ]);
    $paymentsMock->method('create')->willThrowException($exception);

    $processor = $this->processorWithMockClient(['payments' => $paymentsMock]);

    $params = ['token' => 'cnon:declined', 'amount' => '10.00', 'invoiceID' => 'inv-declined'];
    try {
      $processor->$entryPoint($params);
      $this->fail('A declined card must throw.');
    }
    catch (PaymentProcessorException $e) {
      $this->assertSame($message, $e->getMessage());
      $this->assertSame($exception, $e->getPrevious());
    }
  }

  public static function checkoutCardErrorProvider(): array {
    $cases = [];
    foreach (['doPayment', 'doDirectPayment'] as $entryPoint) {
      foreach (self::cardErrorCodeProvider() as $name => [$code, $message]) {
        $cases[$entryPoint . ': ' . $name] = [$entryPoint, $code, $message];
      }
    }
    return $cases;
  }

  /**
   * @dataProvider cardErrorCodeProvider
   */
  public function testCardOnFileDeclineUsesCorePaymentFailureException(string $code, string $message): void {
    $cards = $this->createMock(CardsClient::class);
    $exception = $this->apiException(400, [
      [
        'category' => 'PAYMENT_METHOD_ERROR',
        'code' => $code,
        'detail' => "Authorization error: '{$code}'",
      ],
    ]);
    $cards->method('create')->willThrowException($exception);
    $processor = $this->processorWithMockClient(['cards' => $cards]);

    try {
      // Recurring checkout saves the card through this same entry point.
      $processor->createCardOnFile('customer-1', 'cnon:declined');
      $this->fail('A declined card must throw.');
    }
    catch (PaymentProcessorException $e) {
      $this->assertSame($message, $e->getMessage());
      $this->assertSame($exception, $e->getPrevious());
    }
  }

  /**
   * A card that fails verification when saved on file is a payment failure.
   *
   * The Square sandbox answers CreateCard for its declined, bad-CVV and
   * bad-ZIP test cards with this INVALID_REQUEST_ERROR, not a
   * PAYMENT_METHOD_ERROR, so recurring checkout must not treat it as an
   * unexpected failure.
   */
  public function testCardOnFileVerificationFailureUsesCorePaymentFailureException(): void {
    $cards = $this->createMock(CardsClient::class);
    $exception = $this->apiException(400, [
      [
        'category' => 'INVALID_REQUEST_ERROR',
        'code' => 'INVALID_CARD_DATA',
        'detail' => 'Invalid card data.',
      ],
    ]);
    $cards->method('create')->willThrowException($exception);
    $processor = $this->processorWithMockClient(['cards' => $cards]);

    try {
      $processor->createCardOnFile('customer-1', 'cnon:card-nonce-declined');
      $this->fail('A card that fails verification must throw.');
    }
    catch (PaymentProcessorException $e) {
      $this->assertStringContainsString('The card could not be verified.', $e->getMessage());
      $this->assertSame($exception, $e->getPrevious());
    }
  }

  /**
   * A failed card save is logged with its stack trace: not the card nonce.
   *
   * CiviCRM logs a payment failure's stack trace with its arguments.
   */
  public function testCardNonceIsLeftOutOfStackTraces(): void {
    if (ini_get('zend.exception_ignore_args')) {
      $this->markTestSkipped('Stack traces have no arguments with zend.exception_ignore_args on.');
    }
    $cards = $this->createMock(CardsClient::class);
    $cards->method('create')->willThrowException($this->apiException(400, [
      [
        'category' => 'PAYMENT_METHOD_ERROR',
        'code' => 'CARD_DECLINED',
        'detail' => "Authorization error: 'CARD_DECLINED'",
      ],
    ]));
    $processor = $this->processorWithMockClient(['cards' => $cards]);

    try {
      $processor->createCardOnFile('customer-1', 'cnon:secret-nonce');
      $this->fail('A declined card must throw.');
    }
    catch (PaymentProcessorException $e) {
      $frames = array_filter($e->getTrace(), fn (array $frame): bool => ($frame['function'] ?? '') === 'createCardOnFile');
      $this->assertNotEmpty($frames);
      foreach ($frames as $frame) {
        $this->assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][1]);
      }
      $this->assertStringNotContainsString('cnon:secret-nonce', $e->getTraceAsString());
    }
  }

  /**
   * @dataProvider nonDeclineErrorProvider
   */
  public function testOtherApiFailuresDoNotTriggerPaymentFailureCleanup(int $status, string $category, string $expectedClass): void {
    $exception = $this->apiException($status, [
      [
        'category' => $category,
        'code' => 'TEST_ERROR',
        'detail' => 'Request failed.',
      ],
    ]);
    $result = (new CRM_Square_Gateway($this->processorConfig()))->apiError($exception);

    $this->assertSame($expectedClass, get_class($result));
    $this->assertNotInstanceOf(PaymentProcessorException::class, $result);
  }

  public static function nonDeclineErrorProvider(): array {
    return [
      'invalid request' => [400, 'INVALID_REQUEST_ERROR', CRM_Core_Exception::class],
      'credentials' => [401, 'AUTHENTICATION_ERROR', CRM_Core_Exception::class],
      'rate limit' => [429, 'RATE_LIMIT_ERROR', CRM_Core_Payment_SquareRetryableException::class],
      'server failure' => [503, 'API_ERROR', CRM_Core_Payment_SquareRetryableException::class],
      'uncertain payment outcome' => [500, 'PAYMENT_METHOD_ERROR', CRM_Core_Payment_SquareRetryableException::class],
    ];
  }

  public function testUnconfirmedChargeKeepsTheContributionPageContributionPending(): void {
    $paymentsMock = $this->createMock(PaymentsClient::class);
    $paymentsMock->method('create')->willThrowException(new SquareException('connection timed out'));

    $processor = $this->processorWithMockClient(['payments' => $paymentsMock]);
    $params = ['token' => 'cnon:timeout', 'amount' => '10.00', 'invoiceID' => 'inv-timeout'];

    try {
      $processor->doPayment($params);
      $this->fail('An unconfirmed charge must throw.');
    }
    catch (PaymentProcessorException $e) {
      $this->fail('Square may have charged the card: CiviCRM must not mark the contribution Failed.');
    }
    catch (CRM_Core_Payment_SquareOutcomeUnknownException $e) {
      $this->assertStringContainsString('could not confirm', $e->getMessage());
      $this->assertInstanceOf(CRM_Core_Payment_SquareRetryableException::class, $e->getPrevious());
    }
    $this->assertLogged('error', 'could not confirm the outcome of payment inv-timeout');
  }

  public function testUnconfirmedChargeAtEventRegistrationIsAPaymentFailure(): void {
    $paymentsMock = $this->createMock(PaymentsClient::class);
    $paymentsMock->method('create')->willThrowException($this->apiException(503, [
      ['category' => 'API_ERROR', 'code' => 'SERVICE_UNAVAILABLE', 'detail' => 'Try again.'],
    ]));

    $processor = $this->processorWithMockClient(['payments' => $paymentsMock]);
    $params = ['token' => 'cnon:503', 'amount' => '10.00', 'invoiceID' => 'inv-event'];

    // Event registration only handles PaymentProcessorException; anything
    // else is a fatal error page for the registrant.
    $this->expectException(PaymentProcessorException::class);
    $this->expectExceptionMessage('could not confirm');
    $processor->doPayment($params, 'event');
  }

  /**
   * A back-office form with no contribution yet only handles PaymentProcessorException.
   *
   * @dataProvider backOfficeCheckoutWithoutAContributionProvider
   */
  public function testUnconfirmedChargeOnABackOfficeFormWithoutAContributionIsAPaymentFailure(array $params): void {
    $paymentsMock = $this->createMock(PaymentsClient::class);
    $paymentsMock->method('create')->willThrowException(new SquareException('connection timed out'));

    $processor = $this->processorWithMockClient(['payments' => $paymentsMock]);
    $processor->setBackOffice(TRUE);
    $params += ['token' => 'cnon:timeout', 'amount' => '10.00'];

    try {
      // As those forms call it: without a component, even for an event.
      $processor->doPayment($params);
      $this->fail('An unconfirmed charge must throw.');
    }
    catch (PaymentProcessorException $e) {
      // Staff read it, so it sends them to the Square Dashboard.
      $this->assertStringContainsString('could not confirm', $e->getMessage());
      $this->assertStringContainsString('Square Dashboard', $e->getMessage());
      $this->assertInstanceOf(CRM_Core_Payment_SquareOutcomeUnknownException::class, $e->getPrevious());
    }
  }

  public static function backOfficeCheckoutWithoutAContributionProvider(): array {
    return [
      'Submit Credit Card Payment' => [[]],
      'event registration or membership renewal' => [['invoiceID' => 'inv-staff']],
    ];
  }

  public function testUnconfirmedChargeKeepsABackOfficeFormsPendingContribution(): void {
    $paymentsMock = $this->createMock(PaymentsClient::class);
    $paymentsMock->method('create')->willThrowException(new SquareException('connection timed out'));

    $processor = $this->processorWithMockClient(['payments' => $paymentsMock]);
    $processor->setBackOffice(TRUE);
    // As the back-office contribution and membership forms pass it.
    $params = ['token' => 'cnon:timeout', 'amount' => '10.00', 'invoiceID' => 'inv-staff', 'contributionID' => 42];

    try {
      $processor->doPayment($params);
      $this->fail('An unconfirmed charge must throw.');
    }
    catch (PaymentProcessorException $e) {
      $this->fail('Square may have charged the card: CiviCRM must not mark the contribution Failed.');
    }
    catch (CRM_Core_Payment_SquareOutcomeUnknownException $e) {
      $this->assertStringContainsString('Square Dashboard', $e->getMessage());
    }
  }

  public function testRejectedRequestIsAPaymentFailure(): void {
    $paymentsMock = $this->createMock(PaymentsClient::class);
    $paymentsMock->method('create')->willThrowException($this->apiException(400, [
      ['category' => 'INVALID_REQUEST_ERROR', 'code' => 'CARD_TOKEN_USED', 'detail' => 'Card nonce already used.'],
    ]));

    $processor = $this->processorWithMockClient(['payments' => $paymentsMock]);
    $params = ['token' => 'cnon:used', 'amount' => '10.00', 'invoiceID' => 'inv-used'];

    // Square refused the request, so nothing was charged: CiviCRM's checkout
    // may clean up as for a decline.
    try {
      $processor->doPayment($params);
      $this->fail('A rejected request must throw.');
    }
    catch (PaymentProcessorException $e) {
      $this->assertStringNotContainsString('CARD_TOKEN_USED', $e->getMessage());
      $this->assertStringContainsString('CARD_TOKEN_USED', $e->getPrevious()->getMessage());
    }
  }

  /**
   * The payer reads why Square refused the payment, not a generic message.
   *
   * But not Square's error code or the HTTP status: those go to the log.
   */
  public function testRejectedRequestShowsSquaresExplanation(): void {
    $paymentsMock = $this->createMock(PaymentsClient::class);
    $paymentsMock->method('create')->willThrowException($this->apiException(400, [
      [
        'category' => 'INVALID_REQUEST_ERROR',
        'code' => 'PAYMENT_SOURCE_NOT_ENABLED_FOR_TARGET',
        'detail' => 'This account has not been enabled to take payments',
      ],
    ]));

    $processor = $this->processorWithMockClient(['payments' => $paymentsMock]);
    $params = ['token' => 'cnon:ok', 'amount' => '10.00', 'invoiceID' => 'inv-not-enabled'];

    try {
      $processor->doPayment($params);
      $this->fail('A rejected request must throw.');
    }
    catch (PaymentProcessorException $e) {
      $this->assertSame('This account has not been enabled to take payments.', $e->getMessage());
    }
    $this->assertLogged('error', 'Square API returned HTTP 400. PAYMENT_SOURCE_NOT_ENABLED_FOR_TARGET: This account has not been enabled to take payments');
  }

  /**
   * Square's explanation survives without the exception it came from.
   *
   * In CiviCRM, CRM_Core_Exception does not keep the exception it wraps
   * (PEAR_Exception drops it), so getPrevious() is NULL there, unlike in
   * this test bootstrap.
   */
  public function testUserMessageDoesNotNeedTheSquareException(): void {
    $gateway = new CRM_Square_Gateway($this->processorConfig());
    $apiError = $gateway->apiError($this->apiException(400, [
      [
        'category' => 'INVALID_REQUEST_ERROR',
        'code' => 'PAYMENT_SOURCE_NOT_ENABLED_FOR_TARGET',
        'detail' => 'This account has not been enabled to take payments',
      ],
    ]));
    $asInCiviCrm = new CRM_Core_Exception($apiError->getMessage(), 0, $apiError->getErrorData());

    $this->assertNull($asInCiviCrm->getPrevious());
    $this->assertSame('This account has not been enabled to take payments.', $gateway->userMessage($asInCiviCrm));
  }

  /**
   * A refusal Square did not explain gets the generic message.
   *
   * @dataProvider unexplainedRejectionProvider
   */
  public function testRejectedRequestSquareDidNotExplainShowsTheGenericMessage(string $detail): void {
    $paymentsMock = $this->createMock(PaymentsClient::class);
    $paymentsMock->method('create')->willThrowException($this->apiException(400, [
      ['category' => 'INVALID_REQUEST_ERROR', 'code' => 'BAD_REQUEST', 'detail' => $detail],
    ]));

    $processor = $this->processorWithMockClient(['payments' => $paymentsMock]);
    $params = ['token' => 'cnon:ok', 'amount' => '10.00', 'invoiceID' => 'inv-unexplained'];

    $this->expectException(PaymentProcessorException::class);
    $this->expectExceptionMessage('Your payment could not be processed.');
    $processor->doPayment($params);
  }

  public static function unexplainedRejectionProvider(): array {
    return [
      'no detail' => [''],
      'detail only repeats the code' => ["Invalid value: 'BAD_REQUEST'"],
    ];
  }

  /**
   * A failure that is not Square's answer is not shown to the payer.
   */
  public function testOtherCheckoutFailureShowsTheGenericMessage(): void {
    $paymentsMock = $this->createMock(PaymentsClient::class);
    $paymentsMock->method('create')->willThrowException(new \RuntimeException('Table civicrm_secret is full'));

    $processor = $this->processorWithMockClient(['payments' => $paymentsMock]);
    $params = ['token' => 'cnon:ok', 'amount' => '10.00', 'invoiceID' => 'inv-other'];

    try {
      $processor->doPayment($params);
      $this->fail('A failed checkout must throw.');
    }
    catch (PaymentProcessorException $e) {
      $this->assertSame('Your payment could not be processed. Please try again, or contact us if the problem continues.', $e->getMessage());
    }
  }

  public function testTranslateSquareCardErrorDoesNotShowADetailThatOnlyRepeatsTheCode(): void {
    $error = new Error([
      'category' => 'PAYMENT_METHOD_ERROR',
      'code' => 'PAN_FAILURE',
      'detail' => "Authorization error: 'PAN_FAILURE'",
    ]);
    $message = (new CRM_Square_Gateway($this->processorConfig()))->translateSquareCardError([$error]);
    $this->assertSame('The card could not be processed.', $message);
  }

  /**
   * Assert a message containing $needle was logged at $level.
   */
  private function assertLogged(string $level, string $needle): void {
    foreach (Civi::$logged as [$loggedLevel, $message]) {
      if ($loggedLevel === $level && str_contains($message, $needle)) {
        $this->addToAssertionCount(1);
        return;
      }
    }
    $this->fail("Nothing containing '{$needle}' was logged at level {$level}.");
  }

  /**
   * @dataProvider cardErrorCodeProvider
   */
  public function testTranslateSquareCardErrorHumanMessages(string $code, string $expectedSubstring): void {
    $error = new Error(['category' => 'PAYMENT_METHOD_ERROR', 'code' => $code]);
    $message = $this->callMethod(new CRM_Square_Customers(new CRM_Square_Gateway($this->processorConfig())), 'translateSquareCardError', [[$error]]);
    $this->assertStringContainsString($expectedSubstring, $message);
  }

  public static function cardErrorCodeProvider(): array {
    return [
      'card declined' => ['CARD_DECLINED', 'Your card was declined. Please use a different card.'],
      'generic decline' => ['GENERIC_DECLINE', 'The card was declined by the bank.'],
      'invalid expiration' => ['INVALID_EXPIRATION', 'The card expiration date is invalid.'],
      'cvv failure' => ['CVV_FAILURE', 'The CVV security code is incorrect.'],
      'address verification failure' => [
        'ADDRESS_VERIFICATION_FAILURE',
        'The billing ZIP/postal code did not match the card.',
      ],
      'insufficient funds' => ['INSUFFICIENT_FUNDS', 'The card has insufficient funds.'],
    ];
  }

  public function testTranslateSquareCardErrorFallsBackToDetailForUnknownCodes(): void {
    $error = new Error([
      'category' => 'PAYMENT_METHOD_ERROR',
      'code' => 'SOME_NEW_CODE',
      'detail' => 'A brand new failure reason.',
    ]);
    $message = $this->callMethod(new CRM_Square_Customers(new CRM_Square_Gateway($this->processorConfig())), 'translateSquareCardError', [[$error]]);
    $this->assertSame('A brand new failure reason.', $message);
  }

  public function testTranslateSquareCardErrorFallsBackToGenericMessageWithNoDetail(): void {
    $error = new Error(['category' => 'PAYMENT_METHOD_ERROR', 'code' => 'SOME_NEW_CODE']);
    $message = $this->callMethod(new CRM_Square_Customers(new CRM_Square_Gateway($this->processorConfig())), 'translateSquareCardError', [[$error]]);
    $this->assertSame('The card could not be processed.', $message);
  }

}
