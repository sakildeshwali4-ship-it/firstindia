<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Log;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Utils;

class ApnsHelper
{
    private static ?string $jwt = null;
    private static int $jwtTime = 0;

    public static function send(
        string $deviceToken,
        string $title,
        string $message
    ) {
        Log::info('APNs sending', [
            'token' => substr($deviceToken, 0, 10),
        ]);

        $keyId    = "83XH27ZCNL";
        $teamId   = "5YAJXYB4Z8";
        $bundleId = "com.firstindia.ott";
        $keyPath  = storage_path('app/AuthKey_83XH27ZCNL.p8');

        if (!file_exists($keyPath)) {
            Log::error('APNs key file not found');
            return;
        }

        /* ================= JWT (valid ~60 min) ================= */

        if (!self::$jwt || (time() - self::$jwtTime) > 3500) {

            $header = self::base64url(json_encode([
                'alg' => 'ES256',
                'kid' => $keyId
            ]));

            $claims = self::base64url(json_encode([
                'iss' => $teamId,
                'iat' => time()
            ]));

            openssl_sign(
                "$header.$claims",
                $signature,
                file_get_contents($keyPath),
                'sha256'
            );

            self::$jwt = "$header.$claims." . self::base64url($signature);
            self::$jwtTime = time();
        }

        /* ================= PAYLOAD ================= */

        $payload = json_encode([
            'aps' => [
                'alert' => [
                    'title' => $title,
                    'body'  => $message,
                ],
                'sound' => 'default',
                'badge' => 1,
            ],
        ], JSON_UNESCAPED_UNICODE);

        /* ================= HANDLER (NO RETRIES) ================= */

        $handler = new CurlHandler();
        $stack   = HandlerStack::create($handler);

        /* ================= CLIENT ================= */

        $client = new Client([
            'base_uri' => 'https://api.push.apple.com',
            'handler'  => $stack,

            // 🔥 HARD REQUIREMENTS FOR APNs
            'http_version' => 2.0,
            'timeout' => 20,
            'connect_timeout' => 10,

            // 🔥 VERY IMPORTANT (disable retries & body rewind issues)
            'curl' => [
                CURLOPT_HTTP_VERSION      => 3, // HTTP/2 prior knowledge
                CURLOPT_FORBID_REUSE      => true,
                CURLOPT_FRESH_CONNECT     => true,
            ],

            // 🔥 prevent Guzzle retry & redirect logic
            'allow_redirects' => false,
            'http_errors' => false,
        ]);

        try {

            $response = $client->post("/3/device/{$deviceToken}", [
                'headers' => [
                    'authorization'      => 'bearer ' . self::$jwt,
                    'apns-topic'         => $bundleId,
                    'apns-push-type'     => 'alert',
                    'apns-priority'      => '10',
                    'content-type'       => 'application/json',
                    'Expect'             => '',
                ],

                // 🔥 STREAM BODY (NO REWIND)
                'body' => Utils::streamFor($payload),
            ]);

            if ($response->getStatusCode() !== 200) {
                Log::error('APNs FAILED', [
                    'status' => $response->getStatusCode(),
                    'body'   => (string) $response->getBody(),
                ]);
                return;
            }

            Log::info('APNs SENT SUCCESS', [
                'token' => substr($deviceToken, 0, 10),
            ]);

        } catch (RequestException $e) {

            Log::error('APNs EXCEPTION', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    private static function base64url($data)
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
