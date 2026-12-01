<?php

namespace App\Helpers;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class NotificationHelper
{
    private static function auth(): array
    {
        return Cache::remember('fcm_auth_token', 3500, function () {

            $serviceAccount = json_decode(
                file_get_contents(storage_path('app/firebase.json')),
                true
            );

            $credentials = new ServiceAccountCredentials(
                'https://www.googleapis.com/auth/firebase.messaging',
                $serviceAccount
            );

            $token = $credentials->fetchAuthToken(
                HttpHandlerFactory::build()
            );

            if (empty($token['access_token'])) {
                Log::error('FCM Auth Token Failed');
                throw new \Exception('FCM auth failed');
            }

            return [
                'access_token' => $token['access_token'],
                'project_id'   => $serviceAccount['project_id'],
            ];
        });
    }

    /**
     * SEND PUSH (ANDROID + IOS)
     */
    public static function send(
        string $fcmToken,
        string $title,
        string $message,
        array $data = []
    ): bool {

        $auth = self::auth();
        $projectId = $auth['project_id'];

        $payload = [
            "message" => [
                "token" => 'eDuiWVIoVEsxsTHN1um3G-:APA91bHvQG5MQ_DzsIYAjWB29WLOm4FQeUtWtzUjlwwocv9hqrnTF9u6nEmOCgacDuE3Oo3HLso4Sy73z9ur4P7Ld4oVkQxhOKrJ4IBFxTmDkN2p4P5G3oM',

                "notification" => [
                    "title" => $title,
                    "body"  => $message,
                ],

                // 🔹 iOS APNs config
                "apns" => [
                    "headers" => [
                        "apns-push-type" => "alert",
                        "apns-priority"  => "10",
                    ],
                    "payload" => [
                        "aps" => [
                            "alert" => [
                                "title" => $title,
                                "body"  => $message,
                            ],
                            "sound" => "default",
                            "badge" => 1,
                        ],
                    ],
                ],

                // 🔹 Android
                "android" => [
                    "priority" => "high",
                    "notification" => [
                        "sound" => "default",
                    ],
                ],

                // 🔹 DATA (string only)
                "data" => array_map('strval', array_merge($data, [
                    "click_action" => "FLUTTER_NOTIFICATION_CLICK"
                ])),
            ]
        ];

        $ch = curl_init("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send");

        Log::info('FCM RESPONSE', [ 
            'URL+++++++++++++++++' => $ch
        ]);
        
        Log::info('FCM access_token', [ 
            'URL+++++++++++++++++' => $auth['access_token']
        ]);

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$auth['access_token']}",
                "Content-Type: application/json",
            ],
            CURLOPT_POSTFIELDS => json_encode($payload),
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        Log::info('FCM RESPONSE', [
            'http' => $httpCode,
            'response' => $response
        ]);

        return $httpCode === 200;
    }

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
            "message" => [
                "topic" => $topic,
                "notification" => [
                    "title" => $title,
                    "body"  => $message,
                ],
                "fcm_options" => [
                    "analytics_label" => $label
                ],
                "data" => array_map('strval', array_merge($data, [
                    "click_action" => "FLUTTER_NOTIFICATION_CLICK"
                ])),
            ]
        ];

        $ch = curl_init("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send");

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$auth['access_token']}",
                "Content-Type: application/json",
            ],
            CURLOPT_POSTFIELDS => json_encode($payload),
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $decoded = json_decode($response, true);
 
       

        Log::info('Notification report saved successfully', [
            'label' => $label
        ]);

        return $httpCode === 200;

    } catch (\Exception $e) {
        Log::error('Notification DB Save Failed', [
            'error' => $e->getMessage(),
            'line' => $e->getLine(),
        ]);

        return false;
    }
}


    // public static function sendToTopic(string $topic, string $title, string $message, array $data = []): bool {

    //         $auth = self::auth();
    //         $projectId = $auth['project_id'];

    //         $label = 'push_' . $topic . '_' . now()->format('Ymd_His');

    //         $payload = [
    //             "message" => [
    //                 "topic" => $topic,

    //                 "notification" => [
    //                     "title" => $title,
    //                     "body"  => $message,
    //                 ],

    //                 "fcm_options" => [
    //                     "analytics_label" => $label
    //                 ],

    //                 "apns" => [
    //                     "headers" => [
    //                         "apns-push-type" => "alert",
    //                         "apns-priority"  => "10",
    //                     ],
    //                     "payload" => [
    //                         "aps" => [
    //                             "alert" => [
    //                                 "title" => $title,
    //                                 "body"  => $message,
    //                             ],
    //                             "sound" => "default",
    //                             "badge" => 1,
    //                         ],
    //                     ],
    //                 ],

    //                 "android" => [
    //                     "priority" => "high",
    //                     "notification" => [
    //                         "sound" => "default",
    //                     ],
    //                 ],

    //                 "data" => array_map('strval', array_merge($data, [
    //                     "click_action" => "FLUTTER_NOTIFICATION_CLICK"
    //                 ])),
    //             ]
    //         ];

    //         $ch = curl_init("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send");

    //         curl_setopt_array($ch, [
    //             CURLOPT_POST => true,
    //             CURLOPT_RETURNTRANSFER => true,
    //             CURLOPT_HTTPHEADER => [
    //                 "Authorization: Bearer {$auth['access_token']}",
    //                 "Content-Type: application/json",
    //             ],
    //             CURLOPT_POSTFIELDS => json_encode($payload),
    //         ]);

    //         $response = curl_exec($ch);
    //         $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    //         curl_close($ch);

    //         $decoded = json_decode($response, true);

    //         DB::table('notification_reports')->insert([
    //             'topic' => $topic,
    //             'title' => $title,
    //             'body' => $message,
    //             'analytics_label' => $label,
    //             'message_id' => $decoded['name'] ?? null,
    //             'status' => $httpCode === 200 ? 'success' : 'failed',
    //             'http_code' => $httpCode,
    //             'response' => json_encode($decoded),
    //             'created_at' => now(),
    //             'updated_at' => now(),
    //         ]);

    //         Log::info('FCM TOPIC RESPONSE', [
    //             'topic' => $topic,
    //             'http'  => $httpCode,
    //             'resp'  => $response,
    //         ]);

    //         return $httpCode === 200;
    //     }
}