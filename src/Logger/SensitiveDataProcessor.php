<?php

namespace HiPay\Payment\Logger;

use HiPay\Payment\Enum\HipayLoggerChannel;
use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;

/**
 * Masks credentials in the HiPay log channels.
 *
 * The HiPay log files are downloadable from the administration, so a secret written there
 * leaves the shop. This processor is the safety net: a log line that dumps a credential
 * array still cannot write the secret, whoever wrote that line.
 *
 * Deliberately not implementing Monolog's ProcessorInterface: autoconfiguration would then
 * tag it a third time without a channel, which binds it to every Shopware log channel. The
 * two attributes below are the whole registration.
 */
#[AsMonologProcessor(channel: HipayLoggerChannel::API)]
#[AsMonologProcessor(channel: HipayLoggerChannel::NOTIFICATION)]
class SensitiveDataProcessor
{
    /**
     * Replacement written in place of a sensitive value.
     */
    public const REDACTED = '***';

    /**
     * Keys whose value never belongs in a log file.
     */
    private const SENSITIVE_KEY_PATTERN = '/password|passphrase/i';

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            context: $this->redact($record->context),
            extra: $this->redact($record->extra),
        );
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key)) {
                $data[$key] = self::REDACTED;
                continue;
            }

            if (is_array($value)) {
                $data[$key] = $this->redact($value);
            }
        }

        return $data;
    }
}
