<?php declare(strict_types=1);

namespace Thesaurus;

use Common\Stdlib\PsrMessage;

/**
 * @var Module $this
 * @var \Laminas\ServiceManager\ServiceLocatorInterface $services
 * @var string $newVersion
 * @var string $oldVersion
 *
 * @var \Omeka\Api\Manager $api
 * @var \Omeka\View\Helper\Url $url
 * @var \Omeka\Settings\Settings $settings
 * @var \Doctrine\DBAL\Connection $connection
 * @var \Doctrine\ORM\EntityManager $entityManager
 * @var \Omeka\Mvc\Controller\Plugin\Messenger $messenger
 */
$plugins = $services->get('ControllerPluginManager');
$helpers = $services->get('ViewHelperManager');
$url = $helpers->get('url');
$api = $plugins->get('api');
$translate = $plugins->get('translate');
$settings = $services->get('Omeka\Settings');
$connection = $services->get('Omeka\Connection');
$messenger = $plugins->get('messenger');
$entityManager = $services->get('Omeka\EntityManager');

if (PHP_VERSION_ID < 80100) {
    $message = new \Omeka\Stdlib\Message(
        $translate('The module %1$s requires PHP %2$s or later.'), // @translate
        'Thesaurus', '8.1'
    );
    $messenger->addError($message);
    throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $message);
}

if (!method_exists($this, 'checkModuleActiveVersion') || !$this->checkModuleActiveVersion('Common', '3.4.98')) {
    $message = new \Omeka\Stdlib\Message(
        $translate('The module %1$s should be upgraded to version %2$s or later.'), // @translate
        'Common', '3.4.98'
    );
    $messenger->addError($message);
    throw new \Omeka\Module\Exception\ModuleCannotInstallException((string) $translate('Missing requirement. Unable to upgrade.')); // @translate
}

if (version_compare($oldVersion, '3.0.4', '<')) {
    $sql = <<<SQL
        CREATE TABLE term (
            id INT AUTO_INCREMENT NOT NULL,
            item_id INT NOT NULL,
            scheme_id INT NOT NULL,
            root_id INT DEFAULT NULL,
            broader_id INT DEFAULT NULL,
            position INT DEFAULT NULL,
            INDEX IDX_A50FE78D126F525E (item_id),
            INDEX IDX_A50FE78D65797862 (scheme_id),
            INDEX IDX_A50FE78D79066886 (root_id),
            INDEX IDX_A50FE78D5646636A (broader_id),
            UNIQUE INDEX UNIQ_A50FE78D126F525E65797862 (item_id, scheme_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB;
        ALTER TABLE term ADD CONSTRAINT FK_A50FE78D126F525E FOREIGN KEY (item_id) REFERENCES item (id) ON DELETE CASCADE;
        ALTER TABLE term ADD CONSTRAINT FK_A50FE78D65797862 FOREIGN KEY (scheme_id) REFERENCES item (id) ON DELETE CASCADE;
        ALTER TABLE term ADD CONSTRAINT FK_A50FE78D79066886 FOREIGN KEY (root_id) REFERENCES term (id) ON DELETE CASCADE;
        ALTER TABLE term ADD CONSTRAINT FK_A50FE78D5646636A FOREIGN KEY (broader_id) REFERENCES term (id) ON DELETE CASCADE;
        SQL;
    foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $sql) {
        $connection->executeStatement($sql);
    }
}

if (version_compare($oldVersion, '3.3.7.0', '<')) {
    $this->storeSchemeAndConceptIds();
}

if (version_compare($oldVersion, '3.3.8.0', '<')) {
    $message = new PsrMessage(
        'It is now possible to get thesaurus data for another item without rebuilding it.' // @translate
    );
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.9', '<')) {
    $settings->set('thesaurus_property_descriptor', 'skos:prefLabel');
    $settings->set('thesaurus_property_path', '');
    $settings->set('thesaurus_property_ascendance', '');
    $settings->set('thesaurus_separator', ' :: ');
    $settings->set('thesaurus_select_display', 'ascendance');

    $message = new PsrMessage(
        'Many performance improvements have been implemented. Big thesaurus can be managed instantly.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'It is now possible to import a file and to create a standard thesaurus with all linked resources.' // @translate
    );
    $messenger->addSuccess($message);

    $settings->set('easyadmin_interface', ['resource_public_view']);
    $message = new PsrMessage(
        '{link}New settings{link_end} allow to store the path or the ascendance of each concept automatically or via the update button of the thesaurus.', // @translate
        [
            'link' => sprintf('<a href="%s">', htmlspecialchars($url('admin/default', ['controller' => 'setting'], ['fragment' => 'thesaurus']))),
            'link_end' => '</a>',
        ]
    );
    $message->setEscapeHtml(false);
    $messenger->addSuccess($message);
}

if (version_compare($oldVersion, '3.4.16', '<')) {
    $logger = $services->get('Omeka\Logger');
    $blocksRepository = $entityManager->getRepository(\Omeka\Entity\SitePageBlock::class);

    // Replace Block plus template with Omeka layout template.
    $result = [];
    foreach ($blocksRepository->findBy(['layout' => 'thesaurus']) as $block) {
        $data = $block->getData();
        $template = $data['template'] ?? '';
        $layoutData = $block->getLayoutData() ?? [];
        $existingTemplateName = $layoutData['template_name'] ?? null;
        $templateName = pathinfo($template, PATHINFO_FILENAME);
        if ($templateName && $templateName !== 'thesaurus' && (!$existingTemplateName || $existingTemplateName === 'thesaurus')) {
            $layoutData['template_name'] = $templateName;
            $page = $block->getPage();
            $pageSlug = $page->getSlug();
            $result[$page->getSite()->getSlug()][$pageSlug] = $pageSlug;
        }
        unset($data['template']);
        $block->setLayoutData($layoutData);
    }

    $entityManager->flush();

    if ($result) {
        $result = array_map('array_values', $result);
        $message = new PsrMessage(
            'The template layout of some blocks Thesaurus was renamed. Check matching pages: {json}.', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }
}

if (version_compare($oldVersion, '3.4.17', '<')) {
    /**
     * Migrate blocks of this module to new blocks of Omeka S v4.1.
     *
     * Replace filled settting "heading" by a specific block "Heading".
     * Move setting template to block layout template.
     *
     * @var \Laminas\Log\Logger $logger
     *
     * @see \Omeka\Db\Migrations\MigrateBlockLayoutData
     */
    $logger = $services->get('Omeka\Logger');
    $pageRepository = $entityManager->getRepository(\Omeka\Entity\SitePage::class);
    $blocksRepository = $entityManager->getRepository(\Omeka\Entity\SitePageBlock::class);

    $viewHelpers = $services->get('ViewHelperManager');
    $escape = $viewHelpers->get('escapeHtml');
    $hasBlockPlus = $this->isModuleActive('BlockPlus');

    $pagesUpdated = [];
    $pagesUpdated2 = [];
    foreach ($pageRepository->findAll() as $page) {
        $pageId = $page->getId();
        $pageSlug = $page->getSlug();
        $siteSlug = $page->getSite()->getSlug();
        $position = 0;
        foreach ($page->getBlocks() as $block) {
            $block->setPosition(++$position);
            $layout = $block->getLayout();
            if ($layout !== 'thesaurus') {
                continue;
            }
            $blockId = $block->getId();
            $data = $block->getData() ?: [];

            $heading = $data['heading'] ?? '';
            if (strlen($heading)) {
                $b = new \Omeka\Entity\SitePageBlock();
                $b->setPage($page);
                $b->setPosition(++$position);
                if ($hasBlockPlus) {
                    $b->setLayout('heading');
                    $b->setData([
                        'text' => $heading,
                        'level' => 2,
                    ]);
                } else {
                    $b->setLayout('html');
                    $b->setData([
                        'html' => '<h2>' . $escape($heading) . '</h2>',
                    ]);
                }
                $entityManager->persist($b);
                $block->setPosition(++$position);
                $pagesUpdated[$siteSlug][$pageSlug] = $pageSlug;
            }
            unset($data['heading']);

            $template = $data['template'] ?? null;
            if ($template && $template !== 'common/block-layout/thesaurus') {
                $layoutData = $block->getLayoutData();
                $layoutData['template_name'] = pathinfo($template, PATHINFO_FILENAME);
                $block->setLayoutData($layoutData);
                $pagesUpdated2[$siteSlug][$pageSlug] = $pageSlug;
            }
            unset($data['template']);

            $block->setData($data);
        }
    }

    $entityManager->flush();
    $entityManager->clear();

    if ($pagesUpdated) {
        $result = array_map('array_values', $pagesUpdated);
        $message = new PsrMessage(
            'The setting "heading" was removed from block Thessaurus. New blocks "Heading" or "Html" were prepended to all blocks that had a filled heading. You may check pages for styles: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }

    if ($pagesUpdated2) {
        $result = array_map('array_values', $pagesUpdated2);
        $message = new PsrMessage(
            'The setting "template" was moved to the new block layout settings available since Omeka S v4.1. You may check pages for styles: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addWarning($message);
        $logger->warn($message->getMessage(), $message->getContext());

        $message = new PsrMessage(
            'The template files for the block Thesaurus should be moved from "view/common/block-layout" to "view/common/block-template" in your themes. You may check your themes for pages: {json}', // @translate
            ['json' => json_encode($result, 448)]
        );
        $messenger->addError($message);
        $logger->warn($message->getMessage(), $message->getContext());
    }
}

if (version_compare($oldVersion, '3.4.24', '<')) {
    // Normalize all literal labels of thesaurus concepts and schemes to Unicode
    // NFC, so identical-looking labels become identical byte-wise (avoids
    // duplicates, failed lookups and broken truncation with decomposed input,
    // typically from macOS or some SKOS/CSV exports).
    $sql = <<<'SQL'
        SELECT v.id, v.value
        FROM value v
        WHERE (v.type IS NULL OR v.type = 'literal')
            AND v.value IS NOT NULL
            AND v.resource_id IN (
                SELECT item_id FROM term
                UNION
                SELECT scheme_id FROM term
            )
        SQL;
    $values = $connection->executeQuery($sql)->fetchAllKeyValue();
    $sqlUpdate = 'UPDATE value SET value = :value WHERE id = :id';
    $count = 0;
    foreach ($values as $id => $value) {
        $normalized = \Normalizer::normalize($value, \Normalizer::FORM_C);
        if ($normalized === false || $normalized === $value) {
            continue;
        }
        $connection->executeStatement($sqlUpdate, ['value' => $normalized, 'id' => (int) $id]);
        ++$count;
    }

    if ($count) {
        $message = new PsrMessage(
            '{count} thesaurus labels were normalized to Unicode NFC.', // @translate
            ['count' => $count]
        );
        $messenger->addSuccess($message);
    }
}

if (version_compare($oldVersion, '3.4.25', '<')) {
    // Rename the table "term" to "thesaurus_term" to use a prefixed name.
    $sql = <<<'SQL'
        SELECT COUNT(*)
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'thesaurus_term'
        SQL;
    $exists = (int) $connection->executeQuery($sql)->fetchOne();
    if (!$exists) {
        $sqls = <<<'SQL'
            RENAME TABLE `term` TO `thesaurus_term`;
            ALTER TABLE `thesaurus_term`
                DROP FOREIGN KEY `FK_A50FE78D126F525E`,
                DROP FOREIGN KEY `FK_A50FE78D65797862`,
                DROP FOREIGN KEY `FK_A50FE78D79066886`,
                DROP FOREIGN KEY `FK_A50FE78D5646636A`;
            ALTER TABLE `thesaurus_term`
                DROP INDEX `IDX_A50FE78D126F525E`,
                DROP INDEX `IDX_A50FE78D65797862`,
                DROP INDEX `IDX_A50FE78D79066886`,
                DROP INDEX `IDX_A50FE78D5646636A`,
                DROP INDEX `UNIQ_A50FE78D126F525E65797862`;
            ALTER TABLE `thesaurus_term`
                ADD INDEX `IDX_C633FC11126F525E` (`item_id`),
                ADD INDEX `IDX_C633FC1165797862` (`scheme_id`),
                ADD INDEX `IDX_C633FC1179066886` (`root_id`),
                ADD INDEX `IDX_C633FC115646636A` (`broader_id`),
                ADD UNIQUE INDEX `UNIQ_C633FC11126F525E65797862` (`item_id`, `scheme_id`);
            ALTER TABLE `thesaurus_term`
                ADD CONSTRAINT `FK_C633FC11126F525E` FOREIGN KEY (`item_id`) REFERENCES `item` (`id`) ON DELETE CASCADE,
                ADD CONSTRAINT `FK_C633FC1165797862` FOREIGN KEY (`scheme_id`) REFERENCES `item` (`id`) ON DELETE CASCADE,
                ADD CONSTRAINT `FK_C633FC1179066886` FOREIGN KEY (`root_id`) REFERENCES `thesaurus_term` (`id`) ON DELETE CASCADE,
                ADD CONSTRAINT `FK_C633FC115646636A` FOREIGN KEY (`broader_id`) REFERENCES `thesaurus_term` (`id`) ON DELETE CASCADE;
            SQL;
        foreach (array_filter(explode(";\n", $sqls)) as $sql) {
            $connection->executeStatement($sql);
        }
        $message = new PsrMessage(
            'The table "term" was renamed to "thesaurus_term".' // @translate
        );
        $messenger->addSuccess($message);
    }

    // The migration of the data types is not run automatically: it is delegated
    // to a job, triggered manually, so the admin can review the impact first.
    $message = new PsrMessage(
        'A new data type "thesaurus" can fill values with a thesaurus concept, without a custom vocab or an item set.' // @translate
    );
    $messenger->addSuccess($message);

    $message = new PsrMessage(
        'To add it to the resource templates (and advanced resource template) that currently use the custom vocab of a thesaurus, run the task "Thesaurus: Add thesaurus data type to custom vocab templates" via the module Easy Admin (Check and fix). The custom vocab is kept for compatibility, and existing values remain valid.' // @translate
    );
    $messenger->addWarning($message);
}

if (version_compare($oldVersion, '3.4.26', '<')) {
    // Create the subtype table for the new resource type "Concept". It is
    // required as soon as the entity is mapped: a query on the abstract
    // resource left joins all subtype tables. The table is filled later, when
    // concepts are migrated from items.
    $sql = <<<'SQL'
        SELECT COUNT(*)
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'concept'
        SQL;
    $exists = (int) $connection->executeQuery($sql)->fetchOne();
    if (!$exists) {
        $sqls = [
            <<<'SQL'
                CREATE TABLE `concept` (
                    `id` INT NOT NULL,
                    `scheme_id` INT NOT NULL,
                    `top_id` INT DEFAULT NULL,
                    `broader_id` INT DEFAULT NULL,
                    `position` INT DEFAULT NULL,
                    INDEX `IDX_E74A605065797862` (`scheme_id`),
                    INDEX `IDX_E74A6050C82CB256` (`top_id`),
                    INDEX `IDX_E74A60505646636A` (`broader_id`),
                    UNIQUE INDEX `UNIQ_E74A6050BF39675065797862` (`id`, `scheme_id`),
                    PRIMARY KEY(`id`)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
                SQL,
            'ALTER TABLE `concept` ADD CONSTRAINT `FK_E74A605065797862` FOREIGN KEY (`scheme_id`) REFERENCES `item` (`id`) ON DELETE CASCADE',
            'ALTER TABLE `concept` ADD CONSTRAINT `FK_E74A6050C82CB256` FOREIGN KEY (`top_id`) REFERENCES `concept` (`id`) ON DELETE CASCADE',
            'ALTER TABLE `concept` ADD CONSTRAINT `FK_E74A60505646636A` FOREIGN KEY (`broader_id`) REFERENCES `concept` (`id`) ON DELETE CASCADE',
            'ALTER TABLE `concept` ADD CONSTRAINT `FK_E74A6050BF396750` FOREIGN KEY (`id`) REFERENCES `resource` (`id`) ON DELETE CASCADE',
        ];
        foreach ($sqls as $sql) {
            $connection->executeStatement($sql);
        }
    }

    // The old index table "thesaurus_term" stored the concepts as items. The
    // items are not converted automatically: the conversion updates and removes
    // data, so the administrator selects the thesaurus to process via the task
    // of maintenance. The table is kept until all the thesaurus are converted.
    $sql = <<<'SQL'
        SELECT COUNT(*)
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'thesaurus_term'
        SQL;
    $hasTerm = (int) $connection->executeQuery($sql)->fetchOne();
    if ($hasTerm) {
        $totalTerms = (int) $connection->executeQuery('SELECT COUNT(*) FROM `thesaurus_term`')->fetchOne();
        if ($totalTerms) {
            $message = new PsrMessage(
                'The concepts may now be a dedicated resource type, not mixed with items in browse, search, facets and references. The {count} concepts stored as items are kept as items and still work, so they remain exposed with the items. If you do not need the concepts as items, the task "Convert items into concepts" converts the thesaurus you select.', // @translate
                ['count' => $totalTerms]
            );
            $messenger->addWarning($message);
        }
    }

    // The relations between concepts use the data type "resource:concept" and
    // the scheme is selected among the thesaurus only.
    $this->updateThesaurusTemplates();
}

if (version_compare($oldVersion, '3.4.27', '<')) {
    // The data removed or modified by a conversion into concepts are saved in
    // a table, so the conversion can be reverted.
    $connection->executeStatement(<<<'SQL'
        CREATE TABLE IF NOT EXISTS `thesaurus_backup` (
            `id` INT AUTO_INCREMENT NOT NULL,
            `created` DATETIME NOT NULL,
            `schemes` LONGTEXT NOT NULL COMMENT '(DC2Type:json)',
            `data` LONGTEXT NOT NULL COMMENT '(DC2Type:json)',
            PRIMARY KEY(`id`)
        ) DEFAULT CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci` ENGINE = `InnoDB`
        SQL);

    // The conversion of the items into concepts, done by the previous versions,
    // kept the values filled via a custom vocab and the rows that reference the
    // concepts as items. These data are not fixed automatically: the fix
    // updates and removes data, so the administrator selects the thesaurus to
    // process via the task of maintenance. The classes of the module are not
    // autoloaded during upgrade.
    require_once dirname(__DIR__, 2) . '/src/Stdlib/ConceptValues.php';
    require_once dirname(__DIR__, 2) . '/src/Stdlib/ItemReferences.php';
    require_once dirname(__DIR__, 2) . '/src/Stdlib/TemplateDataTypes.php';

    $conceptValues = new \Thesaurus\Stdlib\ConceptValues($connection);
    $templateDataTypes = new \Thesaurus\Stdlib\TemplateDataTypes($connection);
    $itemReferences = new \Thesaurus\Stdlib\ItemReferences($connection);

    $totalValues = $conceptValues->countCustomVocabValues();
    $totalTemplates = $templateDataTypes->countMissingThesaurusTypes();
    $totalReferences = $itemReferences->countForConcepts();

    if ($totalValues || $totalTemplates || $totalReferences) {
        // The thesaurus to process come from the three issues, so the
        // administrator can select them in the task.
        $schemeIds = array_values(array_unique(array_merge(
            array_keys($conceptValues->schemesWithCustomVocabValues()),
            $templateDataTypes->schemeIdsWithMissingTypes(),
            $itemReferences->schemeIdsWithReferences()
        )));
        $schemes = $schemeIds
            ? $connection
                ->executeQuery(
                    'SELECT `id`, `title` FROM `resource` WHERE `id` IN (:ids) ORDER BY `title`',
                    ['ids' => $schemeIds],
                    ['ids' => \Doctrine\DBAL\Connection::PARAM_INT_ARRAY]
                )
                ->fetchAllKeyValue()
            : [];
        $message = new PsrMessage(
            'Some data of the concepts should be fixed: {count_values} values filled via a custom vocab, {count_templates} template properties and {count_references} rows referencing a concept as an item. Run the task "Fix the data of the concepts" on each thesaurus to process: {thesaurus}.', // @translate
            [
                'count_values' => $totalValues,
                'count_templates' => $totalTemplates,
                'count_references' => $totalReferences,
                'thesaurus' => $schemes
                    ? implode(', ', array_map(fn ($id, $title) => sprintf('#%d (%s)', $id, $title), array_keys($schemes), $schemes))
                    : '-',
            ]
        );
        $messenger->addWarning($message);
    }

    // The version 3.4.26 was never released, but it is installed on some sites,
    // that skip its block above. The templates of the module are updated here
    // too: they are a config of the module, not data of the user.
    $this->updateThesaurusTemplates();

    // The previous versions restricted the templates of the thesaurus to the
    // concepts, even when the concepts of the site are items: the values
    // of these items could not be saved any more. So the data type of the items
    // is restored and the templates are available for the items again. The
    // templates are restricted again by the task that converts the items into
    // concepts. The classes of the module are not autoloaded during upgrade.
    require_once dirname(__DIR__, 2) . '/src/Stdlib/ConceptTemplates.php';

    $conceptTemplates = new \Thesaurus\Stdlib\ConceptTemplates(
        $connection,
        $services->get('Common\EasyMeta'),
        $settings
    );

    $totalTemplates = 0;
    foreach (array_keys(\Thesaurus\Stdlib\ConceptTemplates::PROPERTIES) as $label) {
        $templateId = $conceptTemplates->templateId($label);
        if ($templateId && $conceptTemplates->isUsedByItems($templateId)) {
            $totalTemplates += $conceptTemplates->allowItems();
            break;
        }
    }

    if ($totalTemplates) {
        $message = new PsrMessage(
            'The data type of the items was restored in {count} template properties, because some concepts of this site are items. If you do not need the concepts as items, the task "Convert items into concepts" converts the thesaurus you select.', // @translate
            ['count' => $totalTemplates]
        );
        $messenger->addWarning($message);
    }
}

if (version_compare($oldVersion, '3.4.28', '<')) {
    // The relations of the concepts are kept in a cache to build the tree of a
    // thesaurus quickly. The block may be replayed, so the table and the key
    // are created only when they do not exist.
    $connection->executeStatement(<<<'SQL'
        CREATE TABLE IF NOT EXISTS `thesaurus_tree_cache` (
            `scheme_id` INT NOT NULL,
            `created` DATETIME NOT NULL,
            `data` LONGTEXT NOT NULL COMMENT '(DC2Type:json)',
            PRIMARY KEY(`scheme_id`)
        ) DEFAULT CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci` ENGINE = `InnoDB`
        SQL);
    $sql = <<<'SQL'
        SELECT COUNT(*)
        FROM `information_schema`.`TABLE_CONSTRAINTS`
        WHERE `CONSTRAINT_SCHEMA` = DATABASE()
            AND `TABLE_NAME` = 'thesaurus_tree_cache'
            AND `CONSTRAINT_NAME` = 'FK_74BD0F4965797862'
        SQL;
    if (!(int) $connection->executeQuery($sql)->fetchOne()) {
        $connection->executeStatement(<<<'SQL'
            ALTER TABLE `thesaurus_tree_cache`
            ADD CONSTRAINT `FK_74BD0F4965797862` FOREIGN KEY (`scheme_id`) REFERENCES `item` (`id`) ON DELETE CASCADE
            SQL);
    }
}

if (version_compare($oldVersion, '3.4.30', '<')) {
    // The item set of a thesaurus is identified via its scheme since 3.4.27,
    // so the skos classes of the item sets with a scheme are removed, unless
    // they are used in a navigation, a menu, a setting, a page, a search config
    // or a theme.
    $classes = $connection->executeQuery(<<<'SQL'
        SELECT `resource_class`.`id`, CONCAT(`vocabulary`.`prefix`, ':', `resource_class`.`local_name`)
        FROM `resource_class`
        INNER JOIN `vocabulary` ON `vocabulary`.`id` = `resource_class`.`vocabulary_id`
        WHERE `vocabulary`.`prefix` = 'skos'
            AND `resource_class`.`local_name` IN ('Collection', 'OrderedCollection')
        SQL)->fetchAllKeyValue();
    $itemSetIds = $classes
        ? $connection->executeQuery(
            <<<'SQL'
                SELECT `resource`.`id`, `resource`.`resource_class_id`
                FROM `resource`
                INNER JOIN `item_set` ON `item_set`.`id` = `resource`.`id`
                WHERE `resource`.`resource_class_id` IN (:ids)
                    AND EXISTS (
                        SELECT 1
                        FROM `item_item_set`
                        INNER JOIN `resource` AS `scheme` ON `scheme`.`id` = `item_item_set`.`item_id`
                        INNER JOIN `resource_class` ON `resource_class`.`id` = `scheme`.`resource_class_id`
                        INNER JOIN `vocabulary` ON `vocabulary`.`id` = `resource_class`.`vocabulary_id`
                        WHERE `item_item_set`.`item_set_id` = `resource`.`id`
                            AND `vocabulary`.`prefix` = 'skos'
                            AND `resource_class`.`local_name` = 'ConceptScheme'
                    )
                SQL,
            ['ids' => array_keys($classes)],
            ['ids' => \Doctrine\DBAL\Connection::PARAM_INT_ARRAY]
        )->fetchAllKeyValue()
        : [];
    // Class of each item set, to log the changes.
    $itemSetClasses = $itemSetIds;
    $itemSetIds = array_keys($itemSetIds);

    if ($itemSetIds) {
        // Texts that may contain a query or a term of the classes, by place.
        $texts = [];
        foreach ($connection->executeQuery('SELECT `slug`, `navigation` FROM `site`')->fetchAllKeyValue() as $slug => $navigation) {
            $texts["site $slug: navigation"] = (string) $navigation;
        }
        foreach ($connection->executeQuery('SELECT `site`.`slug`, `site_setting`.`id`, `site_setting`.`value` FROM `site_setting` INNER JOIN `site` ON `site`.`id` = `site_setting`.`site_id`')->fetchAllNumeric() as [$slug, $id, $value]) {
            $texts["site $slug: setting $id"] = (string) $value;
        }
        foreach ($connection->executeQuery('SELECT `id`, `value` FROM `setting`')->fetchAllKeyValue() as $id => $value) {
            $texts["setting $id"] = (string) $value;
        }
        foreach ($connection->executeQuery('SELECT `site`.`slug`, `site_page`.`slug`, `site_page_block`.`data` FROM `site_page_block` INNER JOIN `site_page` ON `site_page`.`id` = `site_page_block`.`page_id` INNER JOIN `site` ON `site`.`id` = `site_page`.`site_id`')->fetchAllNumeric() as [$slug, $page, $data]) {
            $texts["site $slug: page $page"] = (string) $data;
        }
        if ($connection->executeQuery("SHOW TABLES LIKE 'search_config'")->fetchOne()) {
            foreach ($connection->executeQuery('SELECT `slug`, `settings` FROM `search_config`')->fetchAllKeyValue() as $slug => $value) {
                $texts["search config $slug"] = (string) $value;
            }
        }

        // A class is used via its term or via its id in a query, raw or json.
        $patterns = [];
        foreach ($classes as $id => $term) {
            $patterns[] = '~(?<![\w:])' . preg_quote($term, '~') . '(?![\w-])~';
            $patterns[] = '~resource_class_id(?:%5B%5D|\[\])?(?:=|"\s*:\s*\[?\s*"?)' . (int) $id . '(?!\d)~';
        }
        $isUsed = function (string $text) use ($patterns): bool {
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $text)) {
                    return true;
                }
            }
            return false;
        };

        $places = [];
        foreach ($texts as $place => $text) {
            if ($isUsed($text)) {
                $places[] = $place;
            }
        }

        // The templates of the themes of the sites may use the terms.
        $themeManager = $services->get('Omeka\Site\ThemeManager');
        foreach ($connection->executeQuery('SELECT DISTINCT `theme` FROM `site`')->fetchFirstColumn() as $themeId) {
            $theme = $themeManager->getTheme($themeId);
            $themePath = $theme ? $theme->getPath() : null;
            if (!$themePath || !is_dir($themePath)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($themePath, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->isFile()
                    && in_array(strtolower($file->getExtension()), ['php', 'phtml', 'ini'], true)
                    && $isUsed((string) file_get_contents($file->getPathname()))
                ) {
                    $places[] = 'theme file ' . substr($file->getPathname(), strlen(OMEKA_PATH) + 1);
                }
            }
        }

        if ($places) {
            $message = new PsrMessage(
                'The classes "skos:Collection" and "skos:OrderedCollection" of {count} item sets are kept, because they are used: {places}. Check these places, then remove the classes from the item sets.', // @translate
                ['count' => count($itemSetIds), 'places' => implode('; ', $places)]
            );
            $messenger->addWarning($message);
        } else {
            $connection->executeStatement(
                'UPDATE `resource` SET `resource_class_id` = NULL WHERE `id` IN (:ids)',
                ['ids' => $itemSetIds],
                ['ids' => \Doctrine\DBAL\Connection::PARAM_INT_ARRAY]
            );
            $logger = $services->get('Omeka\Logger');
            foreach ($itemSetClasses as $itemSetId => $classId) {
                $logger->notice(
                    'Thesaurus: the class {class} was removed from the item set #{item_set_id}.', // @translate
                    ['class' => $classes[$classId] ?? $classId, 'item_set_id' => $itemSetId]
                );
            }
            $message = new PsrMessage(
                'The classes "skos:Collection" and "skos:OrderedCollection" were removed from {count} item sets of thesaurus, that are identified via their scheme: {item_set_ids}. The changes are logged.', // @translate
                ['count' => count($itemSetIds), 'item_set_ids' => implode(', ', $itemSetIds)]
            );
            $messenger->addSuccess($message);
        }
    }
}
