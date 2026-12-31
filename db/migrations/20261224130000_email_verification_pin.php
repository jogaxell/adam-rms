<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * A 6-digit code next to the link of each email verification (src/common/libs/Auth/EmailVerification.php), and how
 * often someone has tried to guess it. Codes made before have no digits: their links keep working.
 */
final class EmailVerificationPin extends AbstractMigration
{
    public function change(): void
    {
        $this->table('emailVerificationCodes')
            ->addColumn('emailVerificationCodes_pin', 'string', ['limit' => 6, 'null' => true, 'default' => null, 'comment' => 'The 6 digits in the email'])
            ->addColumn('emailVerificationCodes_attempts', 'integer', ['null' => false, 'default' => 0, 'comment' => 'Times the digits have been tried'])
            ->update();
    }
}
