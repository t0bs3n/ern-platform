<?php

namespace App\Teaching;

/** What a contact change did (R3-18). The token exists only until the e-mail is sent. */
final class ContactChange
{
    public function __construct(
        public readonly bool $nameChanged,
        public readonly bool $emailChanged,
        public readonly string $oldEmail,
        #[\SensitiveParameter] public readonly ?string $token,
    ) {}

    public function changedAnything(): bool
    {
        return $this->nameChanged || $this->emailChanged;
    }
}
