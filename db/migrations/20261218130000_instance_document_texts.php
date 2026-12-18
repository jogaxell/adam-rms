<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Editable document texts (fork): a business's own wording for its invoices, quotes and delivery notes - the
 * title, a text before and after the details, every label and the page footer. Only what differs from the
 * defaults is stored, as JSON {documentType: {field: text}}; see bCMS::PROJECT_DOCUMENT_TEXTS.
 */
final class InstanceDocumentTexts extends AbstractMigration
{
    public function change(): void
    {
        $this->table('instances')
            ->addColumn('instances_documentTexts', 'text', ['null' => true, 'after' => 'instances_documentDefaults', 'comment' => 'JSON: the business\'s own document texts, by document type and field (fork)'])
            ->update();
    }
}
