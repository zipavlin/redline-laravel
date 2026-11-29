<?php

namespace Zipavlin\Redline\Providers\Auth;

use Illuminate\Support\Facades\Hash;
use Zipavlin\Redline\Contracts\Listable;
use Zipavlin\Redline\Enums\FieldType;
use Zipavlin\Redline\Enums\Role;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Transports\Field;

/**
 * PIN-gated registration - anyone can register but role is determined by PIN.
 *
 * A reporter PIN grants the reporter role; a developer PIN grants developer;
 * a guest PIN grants guest. Configure via REDLINE_AUTH_PIN_REPORTER,
 * REDLINE_AUTH_PIN_DEVELOPER and REDLINE_AUTH_PIN_GUEST.
 *
 * Because role comes from the PIN, the widget hides the role selector.
 * The first developer to register is auto-promoted to admin if none exists.
 */
class PinAuthProvider extends AuthProvider implements Listable
{
    public static function title(): string
    {
        return 'PIN (secret code required to claim developer role)';
    }

    public static function position(): int
    {
        return 2;
    }

    public function canRegister(): bool
    {
        return true;
    }

    public function canSelectRole(): bool
    {
        return false;
    }

    public function fields(): array
    {
        return [
            Field::make(
                name: 'pin',
                type: FieldType::PIN,
                label: 'PIN',
                placeholder: '#',
                extra: [
                    'length' => max(
                        strlen((string) config('redline.auth.pin.reporter', '')),
                        strlen((string) config('redline.auth.pin.developer', '')),
                        strlen((string) config('redline.auth.pin.guest', '')),
                    ),
                ],
            ),
        ];
    }

    public function rules(): array
    {
        return array_merge(parent::rules(), [
            // Bare `required` so both string and numeric PINs are accepted;
            // both are cast to string before the constant-time comparison.
            'pin' => ['required'],
        ]);
    }

    public function validate(array $data): array
    {
        $errors = parent::validate($data);
        if (! empty($errors)) {
            return $errors;
        }

        $pin = $this->normalizePin($data['pin']);
        $reporterPin = (string) config('redline.auth.pin.reporter', '');
        $developerPin = (string) config('redline.auth.pin.developer', '');
        $guestPin = (string) config('redline.auth.pin.guest', '');

        if ($reporterPin && hash_equals($reporterPin, $pin)) {
            return [];
        }
        if ($developerPin && hash_equals($developerPin, $pin)) {
            return [];
        }
        if ($guestPin && hash_equals($guestPin, $pin)) {
            return [];
        }

        return ['pin' => ['Incorrect PIN.']];
    }

    public function register(array $data): User
    {
        $pin = $this->normalizePin($data['pin']);
        $reporterPin = (string) config('redline.auth.pin.reporter', '');
        $developerPin = (string) config('redline.auth.pin.developer', '');
        $guestPin = (string) config('redline.auth.pin.guest', '');

        $role = match (true) {
            $reporterPin !== '' && hash_equals($reporterPin, $pin) => Role::REPORTER,
            $developerPin !== '' && hash_equals($developerPin, $pin) => Role::DEVELOPER,
            $guestPin !== '' && hash_equals($guestPin, $pin) => Role::GUEST,
            default => Role::REPORTER,
        };
        $role = $this->resolveRole($role);

        return app(User::class)->create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => $role,
            'status' => 'approved',
        ]);
    }

    private function normalizePin(string|array|null $pin): string
    {
        if (empty($pin)) {
            return '';
        }

        if (is_array($pin)) {
            return implode('', $pin);
        }

        return (string) ($pin ?? '');
    }
}
