<?php
declare(strict_types=1);

// Only loaded by the isolated CLI request with the native socket function disabled.
// Reply to the real AMI parser, including its generated ActionIDs, entirely in memory.
if (!function_exists('stream_socket_client')) {
    function stream_socket_client(string $address, &$errno, &$error, float $timeout)
    {
        return fopen('fixtureami://session', 'r+');
    }
}
stream_wrapper_register('fixtureami', CallbackAmi::class);

final class CallbackAmi
{
    public $context;
    public static string $scenario;
    private string $reply = '';
    private string $user = '';
    private bool $closed = false;

    public function stream_open(string $path, string $mode, int $options, &$opened): bool
    {
        return true;
    }

    public function stream_set_option(int $option, int $arg1, int $arg2): bool
    {
        return $option === STREAM_OPTION_READ_TIMEOUT;
    }

    public function stream_read(int $length): string
    {
        $chunk = substr($this->reply, 0, $length);
        $this->reply = substr($this->reply, $length);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->closed;
    }

    public function stream_write(string $message): int
    {
        $headers = [];
        foreach (explode("\r\n", trim($message)) as $line) {
            [$key, $value] = explode(': ', $line, 2);
            $headers[$key] = $value;
        }
        $action = $headers['Action'];
        $id = $headers['ActionID'] ?? '';
        unset($headers['ActionID']);
        if ($action === 'Login') {
            $this->user = $headers['Username'];
            if ($headers['Secret'] !== "fixture-secret-$this->user") {
                throw new RuntimeException('Unexpected fixture credentials');
            }
        }
        if (in_array($action, ['Login', 'Originate', 'Logoff'], true)) {
            $entry = [$this->user, $action === 'Originate' ? $headers : $action];
            file_put_contents(cdr_data_dir() . '/ami.jsonl', json_encode($entry, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
        }
        $frame = function (string $body) use ($id): void {
            $this->reply .= "ActionID: $id\r\n$body\r\n\r\n";
        };
        $scenario = self::$scenario;
        if ($action === 'Logoff') {
            if ($this->user === 'monitor' && $scenario === 'logoff') throw new RuntimeException('fixture-secret');
        } elseif ($action === 'Login' && $this->user === 'monitor' && $scenario === 'login') {
            $frame("Response: Error\r\nMessage: fixture-secret");
        } elseif ($action === 'Originate' && $scenario === 'uncertain') {
            // End the stream after accepting the write but before responding.
            $this->closed = true;
        } elseif ($action === 'Originate' && $scenario === 'rejected') {
            $frame("Response: Error\r\nMessage: fixture-secret");
        } elseif ($action === 'PJSIPShowEndpoints') {
            if ($scenario === 'directory-failure') {
                $frame("Response: Error\r\nMessage: fixture-secret");
                return strlen($message);
            }
            $numbers = match ($scenario) {
                'empty' => [],
                'cap' => array_map(fn($n) => "0$n", range(1000, 1499)),
                default => ['010', '020', '1001', '1002', 'trunk'],
            };
            foreach ($numbers as $number) {
                $frame("Event: EndpointList\r\nObjectType: endpoint\r\nObjectName: $number");
            }
            $frame('Event: EndpointListComplete');
        } elseif ($action === 'QueueStatus') {
            if ($scenario === 'queue-failure') {
                $frame("Response: Error\r\nMessage: fixture-secret");
                return strlen($message);
            }
            if ($scenario !== 'empty') {
                $frame("Event: QueueParams\r\nQueue: demo");
                foreach (['SIP/011', 'IAX2/012', 'PJSIP/013'] as $interface) {
                    $frame("Event: QueueMember\r\nQueue: demo\r\nLocation: $interface");
                }
            }
            $frame('Event: QueueStatusComplete');
        } elseif ($action === 'DeviceStateList' || $action === 'CoreShowChannels') {
            $frame("Event: {$action}Complete");
        } elseif ($action === 'Getvar' && $headers['Variable'] === 'DEVICE_STATE(PJSIP/020)') {
            $frame("Response: Success\r\nValue: UNAVAILABLE");
        } elseif (in_array($action, ['Getvar', 'Login', 'Originate'], true)) {
            $frame('Response: Success');
        } else {
            throw new RuntimeException("Unexpected AMI action: $action");
        }
        return strlen($message);
    }
}
