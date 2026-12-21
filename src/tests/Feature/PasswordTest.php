<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_can_reset_a_forgotten_password(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $this->post('/reset-password', [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'a-new-long-password',
                'password_confirmation' => 'a-new-long-password',
            ])->assertSessionHasNoErrors();

            return true;
        });
        $this->assertTrue(Hash::check('a-new-long-password', $user->fresh()->password));
    }

    public function test_the_reset_link_uses_app_url_and_not_the_host_header(): void
    {
        Notification::fake();
        config(['app.url' => 'https://ir.example.org']);
        $user = User::factory()->create();

        $this->post('http://attacker.example/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, fn (ResetPassword $notification) => str_starts_with($notification->toMail($user)->actionUrl, 'https://ir.example.org/reset-password/'));
    }

    public function test_a_new_password_ends_the_other_sessions(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/account')->assertOk();

        // The password changes in another session.
        $user->forceFill(['password' => 'a-new-long-password'])->save();

        $this->get('/account')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_a_user_can_change_the_password(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put('/user/password', [
            'current_password' => 'password',
            'password' => 'a-new-long-password',
            'password_confirmation' => 'a-new-long-password',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('a-new-long-password', $user->fresh()->password));
    }

    public function test_a_short_password_is_refused(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put('/user/password', [
            'current_password' => 'password',
            'password' => 'short-pass',
            'password_confirmation' => 'short-pass',
        ])->assertSessionHasErrorsIn('updatePassword', 'password');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }
}
