<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ami.php';
require_once __DIR__ . '/extensions.php';

/** Safe, user-facing error for address-book click-to-call. */
final class CdrCallbackException extends RuntimeException
{
    public function __construct(
        string $message,
        private int $status = 400,
        private string $errorCode = 'callback_error',
        private ?int $retryAfter = null
    ) {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function retryAfter(): ?int
    {
        return $this->retryAfter;
    }
}

/** Strict internal extension check: only 2-5 ASCII digits, no trimming or casting. */
function cdr_callback_extension(mixed $value): bool
{
    return is_string($value) && preg_match('/\A[0-9]{2,5}\z/D', $value) === 1;
}

/** Both numbers must be real PJSIP endpoints from the current server-side snapshot. */
function cdr_callback_allowed(array $extensions, string $own, string $target): bool
{
    return cdr_callback_extension($own) && cdr_callback_extension($target) && $own !== $target
        && in_array($own, $extensions, true) && in_array($target, $extensions, true);
}

/**
 * AMI Originate payload: first ring the signed-in employee, then dial the selected
 * internal subscriber on answer. Timeout is milliseconds for Originate and seconds in Dial.
 */
function cdr_callback_originate(string $own, string $target): array
{
    if (!cdr_callback_extension($own) || !cdr_callback_extension($target) || $own === $target) {
        throw new InvalidArgumentException('Некорректные номера вызова');
    }
    return [
        'Action' => 'Originate',
        'Channel' => "PJSIP/$own",
        'Application' => 'Dial',
        'Data' => "PJSIP/$target,25,i",
        'CallerID' => "\"CDRViewer\" <$own>",
        'Timeout' => '20000',
        'Async' => 'true',
    ];
}

/**
 * Separate callback rate limit: one attempt per 2 seconds and at most 10 per
 * 5 minutes for an account. Returns 0 when allowed, or Retry-After seconds.
 */
function cdr_callback_throttle(string $login, ?int $now = null): int
{
    $now ??= time();
    try {
        return cdr_locked('callback-attempts', function () use ($login, $now): int {
            $attempts = cdr_json_read('callback-attempts');
            $normalized = [];
            foreach ($attempts as $rawKey => $entry) {
                if (!is_int($rawKey) && !is_string($rawKey)) {
                    throw new RuntimeException('Invalid callback throttle store');
                }
                $key = (string) $rawKey;
                if (!preg_match('/\A[a-z0-9._-]{3,32}\z/D', $key)
                    || !is_array($entry) || !is_array($entry['times'] ?? null)) {
                    throw new RuntimeException('Invalid callback throttle store');
                }
                $times = [];
                foreach ($entry['times'] as $time) {
                    if (!is_int($time) || $time < 0) {
                        throw new RuntimeException('Invalid callback throttle time');
                    }
                    if ($time > $now - 300) {
                        $times[] = $time;
                    }
                }
                if ($times) {
                    $normalized[$key] = ['times' => $times];
                }
            }
            $times = $normalized[$login]['times'] ?? [];
            $wait = 0;
            if ($times) {
                $last = max($times);
                if ($last > $now - 2) {
                    $wait = max($wait, max(1, 2 - ($now - $last)));
                }
            }
            if (count($times) >= 10) {
                $wait = max($wait, max(1, 300 - ($now - min($times))));
            }
            if ($wait > 0) {
                return $wait;
            }
            $times[] = $now;
            $normalized[$login] = ['times' => $times];
            cdr_json_write('callback-attempts', $normalized);
            return 0;
        });
    } catch (CdrCallbackException $error) {
        throw $error;
    } catch (Throwable $error) {
        error_log('cdrviewer callback: throttle unavailable');
        throw new CdrCallbackException('Не удалось проверить частоту вызовов.', 503, 'callback_throttle');
    }
}

/**
 * Starts a click-to-call between the signed-in user's extension and a known
 * PJSIP subscriber. Only the target comes from the client.
 */
function cdr_callback_start(array $user, mixed $target): array
{
    $own = $user['extension'] ?? null;
    if (!is_string($own) || $own === '') {
        throw new CdrCallbackException('К кабинету не привязан внутренний номер', 409, 'callback_no_extension');
    }
    if (!cdr_callback_extension($own)) {
        throw new CdrCallbackException('Некорректный внутренний номер кабинета', 409, 'callback_own_invalid');
    }
    if (!cdr_callback_extension($target)) {
        throw new CdrCallbackException('Некорректный внутренний номер', 422, 'callback_target_invalid');
    }
    if ($target === $own) {
        throw new CdrCallbackException('Нельзя позвонить на собственный номер', 422, 'callback_self');
    }
    $login = is_string($user['login'] ?? null) ? $user['login'] : '';
    $retry = cdr_callback_throttle($login);
    if ($retry > 0) {
        throw new CdrCallbackException("Слишком часто. Повторите через $retry сек.", 429, 'callback_rate_limit', $retry);
    }

    try {
        $snapshot = cdr_extensions_snapshot();
    } catch (Throwable $error) {
        error_log('cdrviewer callback: extensions unavailable');
        throw new CdrCallbackException('Список абонентов АТС временно недоступен', 503, 'callback_directory');
    }
    $callable = is_array($snapshot['callbackExtensions'] ?? null) ? $snapshot['callbackExtensions'] : [];
    if (!in_array($own, $callable, true)) {
        throw new CdrCallbackException('Ваш внутренний номер не найден на АТС', 409, 'callback_own_missing');
    }
    if (!cdr_callback_allowed($callable, $own, $target)) {
        throw new CdrCallbackException('Абонент не найден в адресной книге', 422, 'callback_target_missing');
    }

    try {
        $config = cdr_ami_config();
        $credentials = cdr_ami_role_credentials($config, 'monitor');
    } catch (Throwable $error) {
        $credentials = null;
    }
    if ($credentials === null) {
        throw new CdrCallbackException('Звонки через АТС не настроены', 503, 'callback_ami_config');
    }
    [$amiUser, $amiSecret] = $credentials;
    $deadline = microtime(true) + 5;
    try {
        $socket = cdr_ami_login($config, $amiUser, $amiSecret, $deadline);
    } catch (Throwable $error) {
        error_log('cdrviewer callback: AMI login failed');
        throw new CdrCallbackException('Не удалось подключиться к АТС', 503, 'callback_ami');
    }
    $sent = false;
    try {
        $headers = cdr_callback_originate($own, $target);
        $sent = true;
        $response = cdr_ami_action($socket, $headers, $deadline);
        if (($response['response'] ?? '') !== 'Success') {
            throw new CdrCallbackException('АТС не приняла запрос на вызов', 503, 'callback_rejected');
        }
        try {
            cdr_ami_write($socket, ['Action' => 'Logoff']);
        } catch (Throwable) {
            // The outgoing call is already accepted; a logoff warning must not report failure.
        }
        return ['accepted' => true, 'extension' => $target];
    } catch (CdrCallbackException $error) {
        throw $error;
    } catch (Throwable $error) {
        error_log('cdrviewer callback: AMI originate failed');
        throw new CdrCallbackException(
            $sent ? 'Не удалось подтвердить запуск вызова. Дождитесь звонка перед повторной попыткой' : 'Не удалось подключиться к АТС',
            503,
            $sent ? 'callback_uncertain' : 'callback_ami'
        );
    } finally {
        fclose($socket);
    }
}
