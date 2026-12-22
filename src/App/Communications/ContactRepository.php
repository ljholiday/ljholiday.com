<?php

declare(strict_types=1);

namespace LjHoliday\App\Communications;

use PDO;

final class ContactRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array<string, mixed> */
    public function findOrCreate(string $email, ?string $displayName = null): array
    {
        $select = $this->db->prepare('SELECT * FROM contacts WHERE email = ?');
        $select->execute([$email]);
        $contact = $select->fetch();
        if ($contact !== false) {
            return $contact;
        }

        $this->db->prepare('INSERT IGNORE INTO contacts (email, display_name) VALUES (?, ?)')->execute([$email, $displayName]);
        $select->execute([$email]);

        return $select->fetch();
    }
}
