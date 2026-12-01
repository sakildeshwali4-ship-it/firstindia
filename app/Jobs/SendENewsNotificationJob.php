<?php

namespace App\Jobs;

use App\Helpers\FcmHelper;
use App\Models\Users;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Foundation\Bus\Dispatchable;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;

class SendENewsNotificationJob implements ShouldQueue
{
    use Dispatchable, Queueable, InteractsWithQueue, SerializesModels;

    public $title;
    public $body;
    public $data;

    public $tries = 1;
    public $timeout = 120;

    public function __construct($title, $body, $data = [])
    {
        $this->title = $title;
        $this->body  = $body;
        $this->data  = $data;
    }

    public function handle()
    {
        Log::info('ENews Job Started');

        FcmHelper::sendToTopic(
            'firstindia_all_users',
            $this->title,
            $this->body,
            [
                'type' => 'general',
                'screen' => 'home'
            ]
        );

        /* ================= ANDROID USERS ================= */
        // $this->processAndroidUsers();

        /* ================= IOS USERS ================= */
        //$this->processIOSUsers();

        Log::info('ENews Job Finished');
    }

    /* =====================================================
       ANDROID PROCESS (CHUNKED – SAFE FOR 20K+ USERS)
    ===================================================== */
    private function processAndroidUsers()
    {
        try {
            $accessToken = $this->getFCMAccessToken();

            if (!$accessToken) {
                Log::error('FCM access token not generated');
                return;
            }

            Users::where('device_type', 'Android')
                ->whereNotNull('device_token')
                ->orderBy('id')
                ->chunk(500, function ($users) use ($accessToken) {

                    foreach ($users as $user) {
                        try {
                            $this->sendAndroidFCMSingle(
                                $user->device_token,
                                $accessToken
                            );
                        } catch (\Throwable $e) {
                            Log::error('Android send failed', [
                                'user_id' => $user->id,
                                'error'   => $e->getMessage()
                            ]);
                        }
                    }

                    // 🔥 small pause (rate-limit protection)
                    usleep(200000); // 0.2 sec
                });

            Log::info('Android notifications completed');

        } catch (\Throwable $e) {
            Log::error('Android block crashed', [
                'error' => $e->getMessage()
            ]);
        }
    }

    /* =====================================================
       IOS PROCESS (CHUNKED – SAFE)
    ===================================================== */
    private function processIOSUsers()
    {
        try {
            Users::where('device_type', 'iOS')
                ->where('id', 3552)
                ->whereNotNull('device_token')
                ->orderBy('id')
                ->chunk(200, function ($users) {

                    foreach ($users as $user) {
                        try {
                            $this->sendIOSNotification($user->device_token);
                        } catch (\Throwable $e) {
                            Log::error('iOS send failed', [
                                'user_id' => $user->id,
                                'error'   => $e->getMessage()
                            ]);
                        }
                    }

                    usleep(200000); // 0.2 sec
                });

            Log::info('iOS notifications completed');

        } catch (\Throwable $e) {
            Log::error('iOS block crashed', [
                'error' => $e->getMessage()
            ]);
        }
    }

    /* =====================================================
       ANDROID SINGLE SEND (UNCHANGED LOGIC)
    ===================================================== */
    private function sendAndroidFCMSingle($deviceToken, $accessToken)
    {
        $serviceAccount = json_decode(
            file_get_contents(storage_path('app/firebase.json')),
            true
        );

        $projectId = $serviceAccount['project_id'];

        $payload = [
            "message" => [
                "token" => $deviceToken,
                "notification" => [
                    "title" => $this->title,
                    "body"  => $this->body
                ],
                "data" => array_merge($this->data, [
                    "click_action" => "FLUTTER_NOTIFICATION_CLICK"
                ])
            ]
        ];

        $ch = curl_init("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$accessToken}",
                "Content-Type: application/json"
            ],
            CURLOPT_POSTFIELDS => json_encode($payload)
        ]);

        curl_exec($ch);
        curl_close($ch);
    }

    /* =====================================================
       IOS APNs (UNCHANGED)
    ===================================================== */
   private function sendIOSAPNs($apnsToken)
    {
        // APNs credentials
        $bundleId   = "com.firstindia.ott";
        $authKeyId  = "83XH27ZCNL";
        $teamId     = "5YAJXYB4Z8";
        $authKey    = file_get_contents(storage_path('app/AuthKey_83XH27ZCNL.p8'));

        if (!$authKey) {
            Log::error("APNs Error: Authentication key missing.");
            return false;
        }

        // Generate JWT (Header + Claims + Signature)
        $jwt = $this->generateJWT($authKey, $authKeyId, $teamId);

        // Prepare the APNs payload
        $payload = [
            'aps' => [
                'alert' => [
                    'title' => 'Sample Notification Title',
                    'body'  => 'This is the body of the push notification.',
                ],
                'badge' => 1,
                'sound' => 'default',
            ],
        ];

        // Send the push notification using Guzzle
        $response = $this->sendPushNotificationWithGuzzle($apnsToken, $jwt, $bundleId, $payload);

        // Log the response
        Log::info("APNs response", [
            'http_code' => $response['http_code'],
            'response'  => $response['response'],
            'error'     => $response['error']
        ]);

        // Check for errors
        if ($response['error']) {
            Log::error("APNs Error", ['error' => $response['error']]);
            return false;
        }

        Log::info("APNs successfully sent");
        return true;
    }


    public static function sendIOSNotification($apnsToken)
    {
        if (!$apnsToken) {
            Log::warning("APNs token missing");
            return ['status' => false, 'message' => 'APNs token missing'];
        }

        $bundleId   = "com.firstindia.ott";
        $authKeyId  = "83XH27ZCNL";
        $teamId     = "5YAJXYB4Z8";
        $privateKey = file_get_contents(storage_path('app/AuthKey_83XH27ZCNL.p8'));

        if (!$privateKey) {
            Log::error("APNs private key missing");
            return ['status' => false, 'message' => 'Private key missing'];
        }

        $header = ['alg'=>'ES256','kid'=>$authKeyId];
        $claims = ['iss'=>$teamId,'iat'=>time()];

        $jwtHeader = self::base64urlNew(json_encode($header));
        $jwtClaims = self::base64urlNew(json_encode($claims));
        $signatureInput = $jwtHeader . "." . $jwtClaims;

        openssl_sign($signatureInput, $signature, $privateKey, 'sha256');
        $jwt = $signatureInput . "." . self::base64urlNew($signature);
        
        Log::info("JWT: " . $jwt);  // Debugging JWT

        $payload = [
            'aps' => [
                'alert' => [
                    'title' => "ggggg",
                    'body'  => "sddsd",
                ],
                'sound' => 'default',
                'badge' => 1,
                'mutable-content' => 1
            ],
            'data' => ''
        ];

        $ch = curl_init("https://api.push.apple.com/3/device/{$apnsToken}");

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                "authorization: bearer {$jwt}",
                "apns-topic: {$bundleId}"
            ],
            CURLOPT_RETURNTRANSFER => true, 
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        if (defined('CURL_HTTP_VERSION_2_0')) {
            curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_2_0);
        }

        $response = curl_exec($ch);
        $err    = curl_error($ch);
        $status   = curl_getinfo($ch, CURLINFO_HTTP_CODE); 
 
        curl_close($ch);

        if ($err) {
            Log::error("APNs Error: " . $err . " Response Code: " . $responseCode . " Response: " . $response);
            return ['status'=>false,'message'=>$err];
        }
 
        return json_decode($response,true) ?: ['status'=>true,'message'=>'Sent'];
    }

    private static function base64urlNew($data)
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64url($data)
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }



    private function getFCMAccessToken()
    {
        $serviceAccount = json_decode(
            file_get_contents(storage_path('app/firebase.json')),
            true
        );

        $now = time();

        $jwtHeader = $this->base64url(json_encode([
            'alg' => 'RS256',
            'typ' => 'JWT'
        ]));

        $jwtClaims = $this->base64url(json_encode([
            'iss'   => $serviceAccount['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud'   => 'https://oauth2.googleapis.com/token',
            'iat'   => $now,
            'exp'   => $now + 3600
        ]));

        openssl_sign(
            $jwtHeader.".".$jwtClaims,
            $signature,
            $serviceAccount['private_key'],
            'sha256'
        );

        $jwt = $jwtHeader.".".$jwtClaims.".".$this->base64url($signature);

        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt
            ])
        ]);

        $response = curl_exec($ch);
        curl_close($ch);

        $token = json_decode($response, true);
        return $token['access_token'] ?? null;
    }
}
