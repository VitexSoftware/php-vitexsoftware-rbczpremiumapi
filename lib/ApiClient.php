<?php

declare(strict_types=1);

/**
 * This file is part of the MultiFlexi package
 *
 * https://github.com/VitexSoftware/php-vitexsoftware-rbczpremiumapi
 *
 * (c) Vítězslav Dvořák <http://vitexsoftware.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace VitexSoftware\Raiffeisenbank;

use VitexSoftware\Raiffeisenbank\Outage\OutageException;
use VitexSoftware\Raiffeisenbank\RateLimit\RateLimiter;
use VitexSoftware\Raiffeisenbank\RateLimit\RateLimitExceededException;

/**
 * Description of ApiClient.
 *
 * @author vitex
 */
class ApiClient extends \GuzzleHttp\Client
{
    /**
     * Operations limited below the general 10 requests per second (per certificate).
     *
     * @var array<string, int>
     */
    public const OPERATION_LIMITS_PER_SECOND = [
        'getTransactionList' => 4,
    ];

    /**
     * ClientID obtained from Developer Portal - when you registered your app with us.
     */
    protected string $xIBMClientId = '';

    /**
     * the end IP address of the client application (no server) in IPv4 or IPv6
     * format. If the bank client (your user) uses a browser by which he
     * accesses your server app, we need to know the IP address of his browser.
     * Always provide the closest IP address to the real end-user possible.
     * (optional).
     */
    protected string $pSUIPAddress = '';

    /**
     * Use mocking for api calls ?
     */
    protected bool $mockMode = false;
    private RateLimiter $rateLimiter;

    /**
     * Path to the certificate file used for mTLS authentication.
     */
    private string $certFilePath = '';

    /**
     * Cached certificate fingerprint for rate limiting.
     */
    private ?string $certFingerprint = null;

    /**
     * Initialize the API client with configuration, certificate validation, and a rate limiter.
     *
     * Accepted $config keys:
     * - 'clientid': client ID from the Developer Portal.
     * - 'cert': array with [pathToP12, password]; when omitted, CERT_FILE and CERT_PASS configuration values are used.
     * - 'clientpubip': client public IP (nearest to the end user).
     * - 'mocking': bool to enable mock endpoints.
     * - 'debug': debug flag.
     *
     * @param array $config client configuration
     *                      - 'clientid': client ID from Developer Portal
     *                      - 'cert': [path, password]
     *                      - 'clientpubip': client public IP
     *                      - 'mocking': bool
     *                      - 'debug': bool
     *                      - 'rate_limit_store': RateLimitStoreInterface instance (optional)
     *                      - 'rate_limit_wait': bool - wait when limited (default true)
     *
     * @throws \Exception if certificate file path (CERT_FILE) is not provided
     * @throws \Exception if certificate password (CERT_PASS) is not provided
     */
    public function __construct(array $config = [])
    {
        if (\array_key_exists('clientid', $config) === false) {
            $this->xIBMClientId = \Ease\Shared::cfg('XIBMCLIENTID');
        } else {
            $this->xIBMClientId = $config['clientid'];
        }

        if (\array_key_exists('cert', $config) === false) {
            $config['cert'] = [\Ease\Shared::cfg('CERT_FILE'), \Ease\Shared::cfg('CERT_PASS')];

            if (empty($config['cert'][0])) {
                throw new \Exception('Certificate (CERT_FILE) not specified');
            }

            if (empty($config['cert'][1])) {
                throw new \Exception('Certificate password (CERT_PASS) not specified');
            }
        }

        $this->certFilePath = $config['cert'][0];

        if (\array_key_exists('debug', $config) === false) {
            $config['debug'] = \Ease\Shared::cfg('API_DEBUG', false);
        }

        if (\array_key_exists('clientpubip', $config)) {
            $this->pSUIPAddress = $config['clientpubip'];
        }

        if (\array_key_exists('mocking', $config)) {
            $this->mockMode = (bool) $config['mocking'];
        }

        if (isset($config['rate_limit_store'])) {
            $limitStore = $config['rate_limit_store'];
        } else {
            $path = $config['rate_limit_path'] ?? \Ease\Shared::cfg('RBAPI_RATE_LIMIT_JSON_FILE', sys_get_temp_dir().'/rbczpremiumapi_rates.json');
            $limitStore = new RateLimit\JsonRateLimitStore($path);
        }

        $waitMode = $config['rate_limit_wait'] ?? (strtolower(\Ease\Shared::cfg('RBAPI_RATE_WAIT_MODE', 'false')) === 'true');
        $lockDir = $config['rate_limit_lock_dir'] ?? \Ease\Shared::cfg('RBAPI_RATE_LIMIT_LOCK_DIR', sys_get_temp_dir());
        $globalRateLimitPerSecond = (int) ($config['global_rate_limit_per_second'] ?? \Ease\Shared::cfg('RBAPI_GLOBAL_RATE_LIMIT_PER_SECOND', 0));
        $maxWaitSeconds = (int) ($config['rate_limit_max_wait_seconds'] ?? \Ease\Shared::cfg('RBAPI_RATE_MAX_WAIT_SECONDS', 300));
        $this->rateLimiter = new RateLimiter($limitStore, $waitMode, $lockDir, $globalRateLimitPerSecond, $maxWaitSeconds);

        parent::__construct($config);
    }

    /**
     * ClientID obtained from Developer Portal.
     *
     * @return string
     */
    public function getXIBMClientId()
    {
        return $this->xIBMClientId;
    }

    /**
     * Keep user public IP here.
     *
     * @return string
     */
    public function getpSUIPAddress()
    {
        return $this->pSUIPAddress;
    }

    /**
     * Use mocking uri for api calls ?
     *
     * @return bool
     */
    public function getMockMode()
    {
        return $this->mockMode;
    }

    /**
     * Obtain Your current Public IP.
     *
     * @deprecated since version 0.1 - Do not use in production Environment!
     *
     * @return string
     */
    public static function getPublicIP()
    {
        $curl = curl_init();
        curl_setopt($curl, \CURLOPT_URL, 'http://httpbin.org/ip');
        curl_setopt($curl, \CURLOPT_RETURNTRANSFER, 1);
        $output = curl_exec($curl);
        curl_close($curl);
        $ip = json_decode($output, true);

        return $ip['origin'];
    }

    /**
     * Source Identifier.
     *
     * @deprecated since version 0.1 - Do not use in production Environment!
     *
     * @return string
     */
    public static function sourceString()
    {
        return substr(__FILE__.'@'.gethostname(), -50);
    }

    /**
     * Try to check certificate readibilty.
     *
     * @param string $certFile path to certificate
     * @param bool   $die      throw exception or return false ?
     *
     * @throws \Exception - Certificate file not found
     *
     * @return bool certificate file
     */
    public static function checkCertificatePresence(string $certFile, bool $die = false): bool
    {
        $found = false;

        if ((file_exists($certFile) === false) || (is_readable($certFile) === false)) {
            $errMsg = 'Cannot read specified certificate file: '.$certFile;
            fwrite(\STDERR, $errMsg.\PHP_EOL);

            if ($die) {
                throw new \Exception($errMsg);
            }
        } else {
            $found = true;
        }

        return $found;
    }

    public static function checkCertificate(string $certFile, string $password): bool
    {
        return self::checkCertificatePresence($certFile) && self::checkCertificatePassword($certFile, $password);
    }

    public static function checkCertificatePassword(string $certFile, string $password): bool
    {
        $certContent = file_get_contents($certFile);

        if (openssl_pkcs12_read($certContent, $certs, $password) === false) {
            fwrite(\STDERR, 'Cannot read PKCS12 certificate file: '.$certFile.\PHP_EOL);

            throw new \Exception('Cannot read PKCS12 certificate file: '.$certFile);
        }

        return true;
    }

    /**
     * Produce a short request identifier used for diagnostics and testing.
     *
     * @deprecated since version 0.1 — Do not use in production environments.
     *
     * @return string the generated request identifier composed from a source token and the current timestamp, truncated to at most 59 characters
     */
    public static function getxRequestId()
    {
        return substr(self::sourceString().'#'.time(), -59);
    }

    /**
     * Calculate and return the SHA1 fingerprint of the certificate used for mTLS.
     *
     * This fingerprint is used as the client identifier for rate limiting,
     * as rate limits in the API are tied to the certificate, not to X-IBM-Client-Id.
     *
     * @throws \Exception if unable to read or parse the certificate
     *
     * @return string SHA1 fingerprint of the certificate in lowercase hex format
     */
    public function getCertificateSerialNumber(): string
    {
        if ($this->certFingerprint !== null) {
            return $this->certFingerprint;
        }

        if (empty($this->certFilePath)) {
            throw new \Exception('Certificate file path not set');
        }

        $certContent = file_get_contents($this->certFilePath);

        if ($certContent === false) {
            throw new \Exception('Unable to read certificate file: '.$this->certFilePath);
        }

        $certs = [];

        if (openssl_pkcs12_read($certContent, $certs, $this->getConfig()['cert'][1]) === false) {
            throw new \Exception('Unable to parse PKCS12 certificate: '.openssl_error_string());
        }

        if (!isset($certs['cert'])) {
            throw new \Exception('Certificate not found in PKCS12 file');
        }

        $certResource = openssl_x509_read($certs['cert']);

        if ($certResource === false) {
            throw new \Exception('Unable to read X509 certificate: '.openssl_error_string());
        }

        $fingerprint = openssl_x509_fingerprint($certResource, 'sha1');

        if ($fingerprint === false) {
            throw new \Exception('Unable to calculate certificate fingerprint: '.openssl_error_string());
        }

        $this->certFingerprint = strtolower($fingerprint);

        return $this->certFingerprint;
    }

    /**
     * Send an HTTP request while enforcing and updating client rate limits.
     *
     * Rate limits are enforced per certificate (not per X-IBM-Client-Id).
     * The certificate fingerprint is used as the client identifier, and the whole
     * check-send-update cycle is serialized (via an exclusive file lock) across
     * concurrent processes sharing that certificate, so parallel tasks (e.g. one
     * per bank account under the same company certificate) can't race past the
     * rate limiter's stale in-store counters and all land in the same request window.
     *
     * @param \Psr\Http\Message\RequestInterface $request the HTTP request to send
     * @param array                              $options Request options to apply to the transfer. See \GuzzleHttp\RequestOptions.
     *
     * @throws \GuzzleHttp\Exception\GuzzleException
     * @throws ApiException                          on HTTP 4xx/5xx other than 429 (message includes error / error_description)
     * @throws OutageException                       if the RB gateway itself reports being down (HTTP 500 + `outage: yes`)
     * @throws RateLimitExceededException            if the client is rate limited and wait mode is disabled
     *
     * @return \Psr\Http\Message\ResponseInterface the HTTP response
     */
    public function send(\Psr\Http\Message\RequestInterface $request, array $options = []): \Psr\Http\Message\ResponseInterface
    {
        $certFingerprint = $this->getCertificateSerialNumber();

        $lock = $this->rateLimiter->acquireLock($certFingerprint);

        try {
            $this->rateLimiter->checkBeforeRequest($certFingerprint);
            $this->paceOperation($certFingerprint, $request);
            $this->throttleGlobally();

            $response = $this->sendAllowingErrorStatus($request, $options);

            $this->updateRateLimitsFromResponse($response);

            if (OutageException::isOutageResponse($response)) {
                throw new OutageException(
                    'Raiffeisenbank API gateway is reporting an outage (HTTP 500, outage: yes)',
                    500,
                    $response->getHeaders(),
                    (string) $response->getBody(),
                );
            }

            $statusCode = $response->getStatusCode();

            if ($statusCode === 429) { // 429 Too Many Requests
                if ($this->rateLimiter->isWaitMode()) {
                    $this->rateLimiter->checkBeforeRequest($certFingerprint);
                    $this->paceOperation($certFingerprint, $request);
                    $this->throttleGlobally();
                    $response = $this->sendAllowingErrorStatus($request, $options);

                    $this->updateRateLimitsFromResponse($response);

                    $statusCode = $response->getStatusCode();
                } else {
                    throw new RateLimitExceededException('Rate limit exceeded (HTTP 429)');
                }
            }

            // sendAllowingErrorStatus() recovers 4xx/5xx so rate-limit headers
            // can be stored. Generated OpenAPI clients then treat those bodies
            // as success models (e.g. GetBalance401Response) and callers crash
            // calling getStatements() on them. Throw a readable ApiException
            // instead — including UNAUTHORISED / "Certificate is terminated".
            if ($statusCode === 429) {
                throw new RateLimitExceededException('Rate limit exceeded (HTTP 429)');
            }

            if ($statusCode >= 400) {
                throw ApiError::fromHttpResponse($response);
            }

            return $response;
        } finally {
            $this->rateLimiter->releaseLock($lock);
        }
    }

    /**
     * Name of the operation a request calls, when that operation has its own lower
     * per-second limit (see {@see OPERATION_LIMITS_PER_SECOND}); null otherwise.
     */
    public static function limitedOperationOf(\Psr\Http\Message\RequestInterface $request): ?string
    {
        if ($request->getMethod() === 'GET' && preg_match('#/rbcz/premium/(api|mock)/accounts/[^/]+/[^/]+/transactions$#', $request->getUri()->getPath())) {
            return 'getTransactionList';
        }

        return null;
    }

    /**
     * Keep an operation with its own lower limit (e.g. getTransactionList, 4 req/s)
     * under that limit; other operations pass through unchanged.
     */
    private function paceOperation(string $certFingerprint, \Psr\Http\Message\RequestInterface $request): void
    {
        $operation = self::limitedOperationOf($request);

        if ($operation !== null) {
            $this->rateLimiter->paceOperation($certFingerprint, $operation, self::OPERATION_LIMITS_PER_SECOND[$operation]);
        }
    }

    /**
     * Enforce the host-wide, self-tracked rate limit shared by every certificate
     * using this store (see {@see RateLimiter::checkGlobalBeforeRequest()}).
     *
     * Serializes the check against concurrent processes via a dedicated lock
     * keyed by {@see RateLimiter::GLOBAL_CLIENT_ID} (distinct from the
     * per-certificate lock already held around this call), then releases it
     * immediately — only the check-and-increment is serialized, not the
     * outbound HTTP call itself.
     *
     * @throws RateLimitExceededException if the host-wide cap is exceeded and wait mode is disabled
     */
    private function throttleGlobally(): void
    {
        $globalLock = $this->rateLimiter->acquireLock(RateLimiter::GLOBAL_CLIENT_ID);

        try {
            $this->rateLimiter->checkGlobalBeforeRequest();
        } finally {
            $this->rateLimiter->releaseLock($globalLock);
        }
    }

    /**
     * Send a request via Guzzle and return the response even when its status code
     * represents an HTTP error.
     *
     * By default Guzzle throws a RequestException (e.g. ClientException for 4xx,
     * ServerException for 5xx) before the caller ever sees the response. That would
     * bypass the 429 handling and rate-limit-header bookkeeping in send(), so here
     * the response is recovered from the exception instead of letting it propagate.
     *
     * @throws \GuzzleHttp\Exception\GuzzleException if the request failed without producing a response (e.g. connection error)
     */
    private function sendAllowingErrorStatus(\Psr\Http\Message\RequestInterface $request, array $options): \Psr\Http\Message\ResponseInterface
    {
        try {
            return parent::send($request, $options);
        } catch (\GuzzleHttp\Exception\RequestException $exception) {
            $response = $exception->getResponse();

            if ($response === null) {
                throw $exception;
            }

            return $response;
        }
    }

    /**
     * Update rate limits from API response headers.
     *
     * Uses the certificate fingerprint as the client identifier for storing rate limits.
     *
     * @param \Psr\Http\Message\ResponseInterface $response the HTTP response containing rate limit headers
     */
    private function updateRateLimitsFromResponse(\Psr\Http\Message\ResponseInterface $response): void
    {
        if ($response->hasHeader('x-ratelimit-remaining-second') && $response->hasHeader('x-ratelimit-remaining-day')) {
            $remainingSecond = (int) $response->getHeaderLine('x-ratelimit-remaining-second');
            $remainingDay = (int) $response->getHeaderLine('x-ratelimit-remaining-day');
            $timestamp = time();
            $certFingerprint = $this->getCertificateSerialNumber();
            $this->rateLimiter->handleRateLimits($certFingerprint, $remainingSecond, $remainingDay, $timestamp);
        }
    }
}
