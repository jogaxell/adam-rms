<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

require_once __DIR__ . '/../../src/common/libs/Booking/BookingConverter.php';

/**
 * Gives every existing assignment its booking line, turns booking groups and free text into sections and lines, and sorts the asset statuses into the warehouse steps. Every job's
 * totals are compared before and after: if one differs, nothing is kept and the message names the job.
 */
final class ConvertAssignmentsToLines extends AbstractMigration
{
    public function up(): void
    {
        $db = $this->getAdapter()->getConnection();
        $converter = new BookingConverter($db);
        $ownTransaction = !$db->inTransaction();
        if ($ownTransaction) $db->beginTransaction();
        try {
            $converter->assignSteps();
            $texts = $converter->convertGroupsAndFreeLines();
            $result = $converter->convertAssignments();
            $converter->dropPlaceholders();
            if ($ownTransaction) $db->commit();
        } catch (Throwable $e) {
            if ($ownTransaction and $db->inTransaction()) $db->rollBack();
            throw $e;
        }
        $this->output->writeln("<info>" . $result['assignments'] . " assignments on " . $result['projects'] . " jobs are now on " . $result['lines'] . " lines, with " . $texts . " lines of free text, all totals unchanged</info>");
    }

    public function down(): void
    {
        throw new \Phinx\Migration\IrreversibleMigrationException("Bookings can't be turned back into the old format. Restore the backup made before the upgrade instead.");
    }
}
