<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

require_once __DIR__ . '/../../src/common/libs/Booking/BookingConverter.php';

/**
 * Gives every existing assignment its booking line and sorts the asset statuses into the warehouse steps. Every job's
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
            $result = $converter->convertAssignments();
            if ($ownTransaction) $db->commit();
        } catch (Throwable $e) {
            if ($ownTransaction and $db->inTransaction()) $db->rollBack();
            throw $e;
        }
        $this->output->writeln("<info>" . $result['assignments'] . " assignments on " . $result['projects'] . " jobs are now on " . $result['lines'] . " lines, all totals unchanged</info>");
    }

    public function down(): void
    {
        $this->execute("UPDATE assetsAssignments SET projectsLines_id = NULL WHERE projectsLines_id IS NOT NULL");
        $this->execute("UPDATE projectsLines SET projectsLines_parent = NULL");
        $this->execute("DELETE FROM projectsLines");
        $this->execute("UPDATE assetsAssignmentsStatus SET assetsAssignmentsStatus_step = NULL");
    }
}
