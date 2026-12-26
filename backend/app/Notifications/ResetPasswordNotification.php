<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ResetPasswordNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public string $token;

    public function __construct(string $token)
    {
        $this->token = $token;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     *
     * @return \Illuminate\Notifications\Messages\MailMessage
     */
    public function toMail(object $notifiable): MailMessage
    {
        $appName = config('app.name');
        $appUrl = rtrim(config('app.url'), '/');

        return (new MailMessage)
            ->subject(__('Reset Password'))
            ->line(__('You are receiving this email because we received a password reset request for your account.'))
            ->line(__('Application: :app', ['app' => $appName]))
            ->action(__('Reset Password'), "$appUrl/password/reset?token={$this->token}&email=" . urlencode($notifiable->email))
            ->line(__('Reset token: :token', ['token' => $this->token]))
            ->line(__('If you did not request a password reset, no further action is required.'))
            ->line(__('This token will expire after :minutes minutes.', ['minutes' => config('auth.passwords.passwords.expire', 60)]));
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'token' => $this->token,
            'email' => $notifiable->email,
        ];
    }
}
