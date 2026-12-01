<?php

namespace App\Jobs;

use App\Helpers\FcmHelper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendBatchPushJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public string $title;
    public string $message;
    public array  $tokens;

    public function __construct(string $title, string $message, array $tokens)
    {
        $this->title   = $title;
        $this->message = $message;
        $this->tokens  = $tokens;
    }

    public function handle(): void
    {  
         foreach ($this->tokens as $token) {
            Log::info('token==========>', [ 'token' => $token]);
            FcmHelper::sendToTopic(
                'firstindia_all_users',
                $this->title,
                $this->message,
                [
                    'type' => 'general',
                    'screen' => 'home'
                ]
            );
            // FcmHelper::send(
            //     $token,
            //     $this->title,
            //     $this->message,
            //     [
            //         'type' => 'enews', // string values only
            //     ]
            // );
        }
    }


}
