<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** Inspections (v2 step 16): a check can be a dropdown. Its options are kept like a single choice's */
final class InspectionDropdownChecks extends AbstractMigration
{
    public function up(): void
    {
        $this->table('inspectionChecks')->changeColumn('inspectionChecks_kind', 'enum', ['values' => ['yesno', 'choice', 'dropdown', 'text', 'reading'], 'null' => false])->update();
    }

    public function down(): void
    {
        $this->execute("UPDATE inspectionChecks SET inspectionChecks_kind = 'choice' WHERE inspectionChecks_kind = 'dropdown'");
        $this->table('inspectionChecks')->changeColumn('inspectionChecks_kind', 'enum', ['values' => ['yesno', 'choice', 'text', 'reading'], 'null' => false])->update();
    }
}
