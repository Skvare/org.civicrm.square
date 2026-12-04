<?php

use Square\SquareClient;
use Square\Exceptions\SquareApiException;
use Square\Exceptions\SquareException;
use Square\Types\Error as SquareError;
use Civi\Payment\Exception\PaymentProcessorException;
use CRM_Square_ExtensionUtil as E;

/**
 * Square API access for one CiviCRM Square payment processor.
 *
 * Owns the processor's credentials and environment (sandbox or production):
 * it builds the Square SDK client, derives idempotency keys, and translates
 * SDK exceptions into CRM_Core_Exception — transient ones into
 * CRM_Core_Payment_SquareRetryableException.
 */
class CRM_Square_Gateway {

  /**
   * Square error codes that mean the card was refused, whatever their category.
   *
   * Square's Cards API reports a card that fails verification when it is
   * saved on file (declined, wrong CVV, wrong ZIP) as INVALID_REQUEST_ERROR /
   * INVALID_CARD_DATA, not as a PAYMENT_METHOD_ERROR, and does not say which.
   */
  public const CARD_REJECTION_CODES = ['INVALID_CARD_DATA'];

  /**
   * Key of apiError()'s exception error data holding userMessage().
   *
   * CiviCRM's exceptions do not keep the exception they wrap: PEAR_Exception
   * ignores CRM_Core_Exception's $previous, so getPrevious() is NULL. What
   * Square said must travel in the exception itself.
   */
  public const USER_MESSAGE = 'square_user_message';

  /**
   * Payment-processor instance configuration (a civicrm_payment_processor row).
   *
   * @var array
   */
  protected array $paymentProcessor;

  /**
   * Returns the Square SDK client to use.
   *
   * @var callable
   */
  private $clientFactory;

  /**
   * Builds Square API access for one payment processor.
   *
   * @param array $paymentProcessor
   *   Row from civicrm_payment_processor.
   * @param callable|null $clientFactory
   *   Returns the \Square\SquareClient to use; defaults to createClient().
   */
  public function __construct(array $paymentProcessor, ?callable $clientFactory = NULL) {
    $this->paymentProcessor = $paymentProcessor;
    $this->clientFactory = $clientFactory ?? fn () => $this->createClient();
  }

  /**
   * ID of this payment processor (civicrm_payment_processor.id).
   */
  public function processorId(): int {
    return (int) ($this->paymentProcessor['id'] ?? 0);
  }

  /**
   * Whether this processor is in test/sandbox mode.
   */
  public function isTestMode(): bool {
    return !empty($this->paymentProcessor['is_test']);
  }

  /**
   * The Square SDK client for this processor.
   */
  public function client(): SquareClient {
    return ($this->clientFactory)();
  }

  /**
   * Build a Square SDK client from this processor's credentials.
   *
   * @return \Square\SquareClient
   */
  public function createClient(): SquareClient {
    return new SquareClient(
      token: $this->getAccessToken(),
      options: ['baseUrl' => $this->getApiBaseUrl()],
    );
  }

  /**
   * Get the Square Location ID from processor config.
   *
   * @return string
   *
   * @throws \CRM_Core_Exception
   */
  public function getLocationId(): string {
    $loc = trim($this->paymentProcessor['signature'] ?? '');
    if (empty($loc)) {
      throw new CRM_Core_Exception('Square location ID is not configured on this payment processor.');
    }
    return $loc;
  }

  /**
   * Get the Square access token from processor config.
   *
   * @return string
   *
   * @throws \CRM_Core_Exception
   */
  protected function getAccessToken() {

    return trim($this->paymentProcessor['password'] ?? '');
  }

  /**
   * Base URL for Square API, depending on mode and config.
   *
   * @return string
   */
  protected function getApiBaseUrl() {
    // Allow overriding via processor config if provided.
    if (!empty($this->paymentProcessor['url_api'])) {
      return rtrim($this->paymentProcessor['url_api'], '/');
    }

    // Fallback: use sensible defaults based on test/live.
    if ($this->isTestMode()) {
      return 'https://connect.squareupsandbox.com';
    }

    return 'https://connect.squareup.com';
  }

  /**
   * Build a retry-stable idempotency key unique to each processor and environment.
   */
  public function idempotencyKey(string $operation, string $reference): string {
    $processorId = (string) ($this->paymentProcessor['id'] ?? '0');
    $environment = $this->isTestMode() ? 'test' : 'live';
    return substr('civi-' . $operation . '-' . hash('sha256', implode(':', [
      $processorId,
      $environment,
      $reference,
    ])), 0, 45);
  }

  /**
   * Invoke the Square SDK client and translate its exceptions to CRM_Core_Exception.
   *
   * @param callable(\Square\SquareClient): mixed $call
   *
   * @return mixed
   *   Whatever $call returns (typically a Square SDK response object).
   *
   * @throws \CRM_Core_Exception
   */
  public function call(callable $call) {
    try {
      return $call($this->client());
    }
    catch (SquareApiException $e) {
      throw $this->apiError($e);
    }
    catch (SquareException $e) {
      // Transport-level failure (timeout, DNS, connection reset, etc.), or
      // a successful response the SDK could not read — so the request may
      // well have succeeded. A queued webhook is retried; a checkout must
      // treat its charge as unconfirmed, not failed (see
      // CRM_Core_Payment_Square::paymentOutcomeUnknown()).
      throw new CRM_Core_Payment_SquareRetryableException('Square API request failed: ' . $e->getMessage(), 0, [], $e);
    }
  }

  /**
   * Convert a Square SDK API exception to the message shape callers expect.
   *
   * HTTP 5xx and 429 are treated as transient (Square-side outage or rate
   * limiting) so webhook processing retries them; 4xx (other than 429)
   * indicates a malformed/rejected request that will fail identically on
   * retry, so it is treated as permanent. Payment-method rejections use
   * PaymentProcessorException so CiviCRM checkout runs its failed-payment
   * cleanup. Other failures do not establish that a payment was declined.
   *
   * @param \Square\Exceptions\SquareApiException $e
   * @param string|null $message
   *   Optional user-facing message, e.g. for a card-on-file rejection.
   *
   * @return \CRM_Core_Exception
   */
  public function apiError(SquareApiException $e, ?string $message = NULL): CRM_Core_Exception {
    $errorDetails = [];
    $isPaymentMethodError = FALSE;
    foreach ($e->getErrors() as $err) {
      $isPaymentMethodError = $isPaymentMethodError
        || $err->getCategory() === 'PAYMENT_METHOD_ERROR'
        || in_array($err->getCode(), self::CARD_REJECTION_CODES, TRUE);
      $code = $err->getCode() ?: 'UNKNOWN';
      $detail = $err->getDetail() ?? '';
      $errorDetails[] = "{$code}: {$detail}";
    }
    $statusCode = $e->getStatusCode();
    $msg = "Square API returned HTTP {$statusCode}.";
    if ($errorDetails) {
      $msg .= ' ' . implode(' | ', $errorDetails);
    }
    if ($statusCode >= 500 || $statusCode === 429) {
      $exceptionClass = CRM_Core_Payment_SquareRetryableException::class;
    }
    elseif ($statusCode >= 400 && $isPaymentMethodError) {
      $exceptionClass = PaymentProcessorException::class;
      $message = $message ?? $this->translateSquareCardError($e->getErrors());
    }
    else {
      $exceptionClass = CRM_Core_Exception::class;
    }
    return new $exceptionClass($message ?? $msg, 0, [self::USER_MESSAGE => $this->squareErrorsMessage($e)], $e);
  }

  /**
   * Translate Square card errors for both payments and cards on file.
   *
   * @param \Square\Types\Error[] $errors
   *   Square card errors.
   *
   * @return string
   */
  public function translateSquareCardError(array $errors): string {
    $messages = [];

    foreach ($errors as $err) {
      $messages[] = $this->errorMessage($err) ?? E::ts('The card could not be processed.');
    }

    return implode(' ', $messages);
  }

  /**
   * What Square said went wrong, worded for the person paying.
   *
   * Square's own explanation of each error (its "detail"), or the wording of
   * errorMessage() for the card errors it knows. Never the HTTP status or
   * Square's error codes (e.g. PAYMENT_SOURCE_NOT_ENABLED_FOR_TARGET), which
   * mean nothing to them: apiError() keeps those in the exception message,
   * for the log.
   *
   * @param \Throwable $e
   *   An exception from call() or apiError(), or one wrapping it.
   *
   * @return string|null
   *   NULL if $e did not come from a Square API error, or Square did not
   *   explain it.
   */
  public function userMessage(\Throwable $e): ?string {
    for ($cause = $e; $cause !== NULL; $cause = $cause->getPrevious()) {
      if ($cause instanceof SquareApiException) {
        return $this->squareErrorsMessage($cause);
      }
      // apiError()'s exception (see USER_MESSAGE).
      if ($cause instanceof CRM_Core_Exception && array_key_exists(self::USER_MESSAGE, (array) $cause->getErrorData())) {
        return $cause->getErrorData()[self::USER_MESSAGE];
      }
    }
    return NULL;
  }

  /**
   * Square's explanation of a failed API call, worded for the person paying.
   *
   * @param \Square\Exceptions\SquareApiException $e
   *
   * @return string|null
   *   NULL if Square did not explain it.
   */
  protected function squareErrorsMessage(SquareApiException $e): ?string {
    $messages = array_filter(array_map([$this, 'errorMessage'], $e->getErrors()));
    return $messages ? implode(' ', array_unique($messages)) : NULL;
  }

  /**
   * One Square error, worded for the person paying.
   *
   * @param \Square\Types\Error $err
   *
   * @return string|null
   *   NULL if Square gave no explanation fit to show them.
   */
  protected function errorMessage(SquareError $err): ?string {
    switch ($err->getCode()) {
      case 'CARD_DECLINED':
        return E::ts('Your card was declined. Please use a different card.');

      case 'GENERIC_DECLINE':
        return E::ts('The card was declined by the bank.');

      case 'INVALID_EXPIRATION':
        return E::ts('The card expiration date is invalid.');

      case 'CVV_FAILURE':
        return E::ts('The CVV security code is incorrect.');

      case 'ADDRESS_VERIFICATION_FAILURE':
        return E::ts('The billing ZIP/postal code did not match the card.');

      case 'INSUFFICIENT_FUNDS':
        return E::ts('The card has insufficient funds.');

      case 'INVALID_CARD_DATA':
        return E::ts('The card could not be verified. Please check the card number, expiration date, security code and billing ZIP/postal code, or use a different card.');
    }

    $detail = trim((string) $err->getDetail());
    // Square's explanation of some errors only repeats its error code (e.g.
    // "Authorization error: 'PAN_FAILURE'"), which explains nothing.
    if ($detail === '' || preg_match('/\b[A-Z0-9]+(?:_[A-Z0-9]+)+\b/', $detail)) {
      return NULL;
    }
    return preg_match('/[.!?]$/', $detail) ? $detail : "{$detail}.";
  }

}
