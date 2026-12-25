<?php

use Phinx\Migration\AbstractMigration;

/**
 * Document settings (fork): one column for what documents say about the business (tax numbers, bank, register, accent
 * colour, payment days ...). Two duplicates are merged into one setting each; the old values stay where they were:
 *  - an invoice's or quote's "text at the end" is appended to its footer (terms and payment), which printed right before it
 *  - a Crewmail colour other than the default becomes the business's accent colour
 */
class DocumentSettings extends AbstractMigration
{
    public function up(): void
    {
        $this->table('instances')
            ->addColumn('instances_documentSettings', 'text', ['null' => true, 'default' => null, 'after' => 'instances_documentTexts'])
            ->update();

        $columns = ["invoice" => "instances_termsAndPayment", "quote" => "instances_quoteTerms"];
        foreach ($this->fetchAll("SELECT instances_id, instances_termsAndPayment, instances_quoteTerms, instances_documentTexts, instances_documentDefaults, instances_crewmailSettings FROM instances") as $instance) {
            $changes = [];
            $texts = json_decode((string) $instance['instances_documentTexts'], true);
            $ticks = json_decode((string) $instance['instances_documentDefaults'], true);
            if (!is_array($ticks)) $ticks = [];
            $merged = false;
            foreach ($columns as $type => $column) {
                $closing = $texts[$type]['closing'] ?? null;
                if (!is_string($closing)) continue;
                $closing = trim($closing);
                $terms = trim((string) $instance[$column]);
                $printed = ($ticks[$type]['paymentTerms'] ?? true) !== false;
                if ($closing !== '' and $closing !== '-') {
                    // A footer that is there but not printed by default would hide the text: then both stay as they are
                    if (!$printed and $terms !== '') continue;
                    $closing = htmlspecialchars($closing, ENT_NOQUOTES);
                    $changes[$column] = $terms === '' ? $closing : $terms . "\n\n" . $closing;
                    if (!$printed) {
                        $ticks[$type]['paymentTerms'] = true;
                        $changes['instances_documentDefaults'] = json_encode($ticks);
                    }
                }
                unset($texts[$type]['closing']);
                if (!$texts[$type]) unset($texts[$type]);
                $merged = true;
            }
            if ($merged) $changes['instances_documentTexts'] = $texts ? json_encode($texts) : null;

            $accent = json_decode((string) $instance['instances_crewmailSettings'], true)['accent'] ?? null;
            if (is_string($accent) and preg_match('/^#[0-9a-fA-F]{6}$/', $accent) and strtoupper($accent) !== '#18E7D3') $changes['instances_documentSettings'] = json_encode(["accent" => strtoupper($accent)]);

            if (!$changes) continue;
            $set = implode(", ", array_map(fn($column) => "`" . $column . "` = ?", array_keys($changes)));
            $this->execute("UPDATE instances SET " . $set . " WHERE instances_id = " . (int) $instance['instances_id'], array_values($changes));
        }
    }

    public function down(): void
    {
        $this->table('instances')->removeColumn('instances_documentSettings')->update();
    }
}
