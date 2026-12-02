<?php

namespace App\Enums;

enum AdminRole: string
{
    case SuperAdmin = 'super_admin';
    case Admin = 'admin';
    case Staff = 'staff';
    case Client = 'client';

    public static function fromRaw(?string $role): self
    {
        $normalized = strtolower(trim((string) ($role ?? '')));

        return match ($normalized) {
            'super_admin', 'superadmin' => self::SuperAdmin,
            'admin', '' => self::Admin,
            'staff' => self::Staff,
            'client' => self::Client,
            default => self::Client,
        };
    }

    /**
     * @return list<self>
     */
    public static function assignableCases(): array
    {
        return [
            self::Admin,
            self::Staff,
            self::Client,
        ];
    }

    /**
     * @return list<string>
     */
    public static function assignableValues(): array
    {
        return array_map(static fn (self $role): string => $role->value, self::assignableCases());
    }

    public function labelKey(): string
    {
        return 'admin.roles.'.$this->value;
    }

    public function label(): string
    {
        return __($this->labelKey());
    }

    public function descriptionKey(): string
    {
        return 'admin.roles.'.$this->value.'_description';
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::SuperAdmin => 'bg-amber-100 text-amber-800',
            self::Admin => 'bg-blue-100 text-blue-800',
            self::Staff => 'bg-emerald-100 text-emerald-800',
            self::Client => 'bg-violet-100 text-violet-800',
        };
    }

    public function sortOrder(): int
    {
        return match ($this) {
            self::SuperAdmin => 0,
            self::Admin => 1,
            self::Staff => 2,
            self::Client => 3,
        };
    }

    public function defaultProjectScopeMode(): string
    {
        return match ($this) {
            self::SuperAdmin, self::Admin => 'all',
            self::Staff, self::Client => 'assigned',
        };
    }

    public function enforcesAssignedProjectScope(): bool
    {
        return $this === self::Staff || $this === self::Client;
    }

    public function supportsAiExecution(): bool
    {
        return $this !== self::Client;
    }

    public function supportsApiTokens(): bool
    {
        return $this === self::SuperAdmin || $this === self::Admin;
    }

    public function supportsBrowserOperations(): bool
    {
        return $this !== self::Client;
    }

    public function homeRoute(): string
    {
        return $this === self::Client ? 'admin.projects.index' : 'admin.dashboard';
    }
}
