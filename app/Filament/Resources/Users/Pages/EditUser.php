<?php

declare(strict_types=1);

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Helpers\PasswordResetHelper;
use App\Models\User;
use App\Notifications\WelcomeNotification;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Override;

final class EditUser extends EditRecord
{
    #[Override]
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('resend_welcome_mail')
                ->label('Welkom mail opnieuw versturen')
                ->icon('heroicon-m-envelope')
                ->requiresConfirmation()
                ->action(function (): void {
                    $user = $this->record;
                    if (! ($user instanceof User) || ! $user->first_name) {
                        return;
                    }

                    $link = PasswordResetHelper::generateLink($user);
                    $user->notify(new WelcomeNotification($user->first_name, $link));
                })
                ->hidden(function (): bool {
                    $user = $this->record;
                    if (! ($user instanceof User) || ! $user->first_name) {
                        return false;
                    }

                    return $user->hasVerifiedEmail();
                }),
            DeleteAction::make(),
        ];
    }
}
