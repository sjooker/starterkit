<?php

declare(strict_types=1);

namespace App\Helpers;

use App\Models\User;
use Filament\Facades\Filament;

final class PasswordResetHelper
{
    public static function generateLink(User $user)
    {
        $token = app('auth.password.broker')->createToken($user);

        return Filament::getResetPasswordUrl($token, $user);
    }
}
