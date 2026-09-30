<?php

use App\Models\User;
use Filament\Auth\Notifications\ResetPassword;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

it('sends the link for a new password in German', function () {
    Notification::fake();
    Filament::setCurrentPanel('global');
    $user = User::factory()->create(['email' => 'nina@example.org']);

    Livewire::test(RequestPasswordReset::class)
        ->fillForm(['email' => 'nina@example.org'])
        ->call('request')
        ->assertHasNoFormErrors();

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
        $mail = $notification->toMail($user);
        $html = (string) $mail->render();

        return $mail->subject === 'Neues Passwort für Foodpecker'
            && str_contains($html, 'Neues Passwort festlegen')
            && str_contains($html, 'Alle Rechte vorbehalten.')
            && ! str_contains($html, 'Regards');
    });
});
