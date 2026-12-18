<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * Calls callback addresses with curl. Redirects are not followed: EveryPay's callback expects the answer itself.
 */
final class CurlSender implements Sender
{
    /**
     * Sends a GET and reports the answer's status, 0 when there was no answer.
     *
     * @param string $url
     * @param int $timeout seconds
     * @param bool $verifyTls whether https checks the certificate
     * @return array{status: int, error: string}
     */
    public function get(string $url, int $timeout, bool $verifyTls): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_USERAGENT => 'fake-everypay/' . App::VERSION,
            CURLOPT_SSL_VERIFYPEER => $verifyTls,
            CURLOPT_SSL_VERIFYHOST => $verifyTls ? 2 : 0,
        ]);
        curl_exec($curl);

        return ['status' => (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'error' => curl_error($curl)];
    }
}
