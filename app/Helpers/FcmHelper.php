<?php
namespace App\Helpers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class FcmHelper
{
    /**
     * Get Firebase OAuth access token without google/auth package.
     */
    private static function auth(): array
    {
        return Cache::remember('fcm_auth_token', 3500, function () {

            $serviceAccountPath = storage_path('app/firebase.json');

            if (!file_exists($serviceAccountPath)) {
                throw new \Exception('Firebase service account file not found.');
            }

            $serviceAccount = json_decode(
                file_get_contents($serviceAccountPath),
                true
            );

            if (
                empty($serviceAccount['client_email']) ||
                empty($serviceAccount['private_key']) ||
                empty($serviceAccount['project_id'])
            ) {
                throw new \Exception('Invalid Firebase service account JSON.');
            }

            $now = time();

            // JWT Header
            $header = self::base64UrlEncode(
                json_encode([
                    'alg' => 'RS256',
                    'typ' => 'JWT',
                ])
            );

            // JWT Payload
            $payload = self::base64UrlEncode(
                json_encode([
                    'iss' => $serviceAccount['client_email'],
                    'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                    'aud' => 'https://oauth2.googleapis.com/token',
                    'iat' => $now,
                    'exp' => $now + 3600,
                ])
            );

            $unsignedToken = $header . '.' . $payload;

            // Sign JWT using Firebase private key
            $privateKey = openssl_pkey_get_private(
                $serviceAccount['private_key']
            );

            if (!$privateKey) {
                throw new \Exception('Unable to load Firebase private key.');
            }

            $signature = '';

            $success = openssl_sign(
                $unsignedToken,
                $signature,
                $privateKey,
                OPENSSL_ALGO_SHA256
            );

            if (!$success) {
                throw new \Exception('Unable to sign Firebase JWT.');
            }

            $jwt = $unsignedToken . '.' . self::base64UrlEncode($signature);

            // Exchange JWT for Google OAuth access token
            $ch = curl_init('https://oauth2.googleapis.com/token');

            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/x-www-form-urlencoded',
                ],
                CURLOPT_POSTFIELDS => http_build_query([
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ]),
            ]);

            $response = curl_exec($ch);

            if ($response === false) {
                $error = curl_error($ch);
                curl_close($ch);

                throw new \Exception(
                    'Google OAuth request failed: ' . $error
                );
            }

            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            curl_close($ch);

            $token = json_decode($response, true);

            if (
                $httpCode !== 200 ||
                empty($token['access_token'])
            ) {
                Log::error('FCM Auth Token Failed', [
                    'http_code' => $httpCode,
                    'response' => $response,
                ]);

                throw new \Exception(
                    'FCM authentication failed.'
                );
            }

            return [
                'access_token' => $token['access_token'],
                'project_id' => $serviceAccount['project_id'],
            ];
        });
    }

    /**
     * Send notification to FCM topic.
     */
    public static function sendToTopic(
        string $topic,
        string $title,
        string $message,
        array $data = []
    ): bool {

        try {

            $auth = self::auth();

            $projectId = $auth['project_id'];

            $label = 'push_' . $topic . '_' . now()->format('Ymd_His');

            $payload = [
                'message' => [

                    // Topic name
                    'topic' => $topic,

                    // Notification
                    'notification' => [
                        'title' => $title,
                        'body' => $message,
                    ],

                    // Analytics
                    'fcm_options' => [
                        'analytics_label' => $label,
                    ],

                    // Android
                    'android' => [
                        'priority' => 'high',
                        'notification' => [
                            'sound' => 'default',
                        ],
                    ],

                    // iOS
                    'apns' => [
                        'headers' => [
                            'apns-push-type' => 'alert',
                            'apns-priority' => '10',
                        ],
                        'payload' => [
                            'aps' => [
                                'alert' => [
                                    'title' => $title,
                                    'body' => $message,
                                ],
                                'sound' => 'default',
                                'badge' => 1,
                            ],
                        ],
                    ],

                    // Custom data
                    'data' => array_map(
                        'strval',
                        array_merge($data, [
                            'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                        ])
                    ),
                ],
            ];

            $url = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";

            $ch = curl_init($url);

            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $auth['access_token'],
                    'Content-Type: application/json',
                ],
                CURLOPT_POSTFIELDS => json_encode($payload),
            ]);

            $response = curl_exec($ch);

            if ($response === false) {

                $error = curl_error($ch);

                curl_close($ch);

                Log::error('FCM CURL Error', [
                    'topic' => $topic,
                    'error' => $error,
                ]);

                return false;
            }

            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            curl_close($ch);

            Log::info('FCM TOPIC RESPONSE', [
                'topic' => $topic,
                'title' => $title,
                'label' => $label,
                'http' => $httpCode,
                'response' => $response,
            ]);

            return $httpCode === 200;

        } catch (\Throwable $e) {

            Log::error('FCM Topic Notification Failed', [
                'topic' => $topic,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Base64 URL encode.
     */
    private static function base64UrlEncode(string $data): string
    {
        return rtrim(
            strtr(
                base64_encode($data),
                '+/',
                '-_'
            ),
            '='
        );
    }
}
