<?php declare(strict_types=1);

namespace ThesaurusTest\Controller\Admin;

use CommonTest\AbstractHttpControllerTestCase;
use ThesaurusTest\ThesaurusTestTrait;

/**
 * Tests for the Thesaurus admin controller.
 */
class ThesaurusControllerTest extends AbstractHttpControllerTestCase
{
    use ThesaurusTestTrait;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function tearDown(): void
    {
        $this->cleanupResources();
        parent::tearDown();
    }

    /**
     * Test that browse action can be accessed.
     */
    public function testBrowseActionCanBeAccessed(): void
    {
        $this->dispatch('/admin/thesaurus');
        $this->assertControllerName('Thesaurus\Controller\Admin\ThesaurusController');
        $this->assertActionName('browse');
    }

    /**
     * Test that browse action with explicit path can be accessed.
     */
    public function testBrowseExplicitRouteExists(): void
    {
        $this->dispatch('/admin/thesaurus/browse');
        $this->assertControllerName('Thesaurus\Controller\Admin\ThesaurusController');
        $this->assertActionName('browse');
    }

    /**
     * Test that convert action can be accessed.
     */
    public function testConvertActionCanBeAccessed(): void
    {
        $this->dispatch('/admin/thesaurus/convert');
        $this->assertControllerName('Thesaurus\Controller\Admin\ThesaurusController');
        $this->assertActionName('convert');
    }

    /**
     * Test that show action requires a valid item ID.
     */
    public function testShowActionRequiresValidItem(): void
    {
        $this->dispatch('/admin/thesaurus/999999');
        $this->assertResponseStatusCode(404);
    }

    /**
     * Test that structure action requires a valid item ID.
     */
    public function testStructureActionRequiresValidItem(): void
    {
        $this->dispatch('/admin/thesaurus/999999/structure');
        $this->assertResponseStatusCode(404);
    }

    /**
     * Test that flat action redirects without prior conversion.
     */
    public function testFlatActionRedirectsWithoutResult(): void
    {
        $this->dispatch('/admin/thesaurus/flat');
        $this->assertResponseStatusCode(302);
    }

    /**
     * Test that upload action requires POST method.
     */
    public function testUploadActionRequiresPost(): void
    {
        $this->dispatch('/admin/thesaurus/upload');
        $this->assertResponseStatusCode(302);
    }

    /**
     * The sidebar of the rollback says that there is no backup.
     */
    public function testRollbackSidebarWithoutBackup(): void
    {
        $this->cleanupBackups();
        $this->dispatch('/admin/thesaurus/maintenance-sidebar?task=convert-concepts-to-items');
        $this->assertResponseStatusCode(200);
        $this->assertStringContainsString('There is no backup', $this->getResponse()->getContent());
    }

    /**
     * The sidebar of the rollback displays the date of the last backup and says
     * that the current data are kept.
     */
    public function testRollbackSidebarWithBackup(): void
    {
        $scheme = $this->createItem(['dcterms:title' => [['@value' => 'ZZ scheme']]]);
        $connection = $this->getServiceLocator()->get('Omeka\Connection');
        $backupId = (new \Thesaurus\Stdlib\ReferencesBackup($connection))
            ->save([(int) $scheme->id()], ['item_site' => ['column' => 'item_id', 'rows' => [['item_id' => 1, 'site_id' => 1]]]]);
        $created = (string) $connection
            ->executeQuery('SELECT `created` FROM `thesaurus_backup` WHERE `id` = ?', [$backupId])
            ->fetchOne();

        $this->dispatch('/admin/thesaurus/maintenance-sidebar?task=convert-concepts-to-items');

        $content = $this->getResponse()->getContent();
        $this->assertStringContainsString('The current data are kept', $content);
        $this->assertStringContainsString('#' . $backupId . ', ' . $created, $content);
        $this->cleanupBackups();
    }

    public function testBrowseConceptsOfScheme(): void
    {
        $scheme = $this->createThesaurus('Zz browse concepts', ['Europe', '- France', '- Italy', 'Asia']);
        $this->assertBrowseLists($scheme->id(), ['Europe', 'France', 'Italy', 'Asia']);
    }

    /**
     * Create a thesaurus kept as items, not converted into concepts.
     *
     * @return array The scheme, the top concept and its narrower concepts.
     */
    protected function createThesaurusOfItems(): array
    {
        $easyMeta = $this->getServiceLocator()->get('Common\EasyMeta');
        $resource = fn ($term, $id) => ['type' => 'resource:item', 'property_id' => $easyMeta->propertyId($term), 'value_resource_id' => $id];
        $literal = fn ($term, $value) => ['type' => 'literal', 'property_id' => $easyMeta->propertyId($term), '@value' => $value];
        $create = function (array $data) {
            $item = $this->api()->create('items', $data)->getContent();
            $this->createdResources[] = ['type' => 'items', 'id' => $item->id()];
            return $item;
        };
        $conceptClass = ['o:id' => $easyMeta->resourceClassId('skos:Concept')];

        $scheme = $create([
            'o:resource_class' => ['o:id' => $easyMeta->resourceClassId('skos:ConceptScheme')],
            'dcterms:title' => [$literal('dcterms:title', 'Zz items scheme')],
        ]);
        $top = $create([
            'o:resource_class' => $conceptClass,
            'dcterms:title' => [$literal('dcterms:title', 'Zz Europe')],
            'skos:prefLabel' => [$literal('skos:prefLabel', 'Zz Europe')],
            'skos:inScheme' => [$resource('skos:inScheme', $scheme->id())],
            'skos:topConceptOf' => [$resource('skos:topConceptOf', $scheme->id())],
        ]);
        $narrowers = [];
        foreach (['Zz France', 'Zz Italy'] as $label) {
            $narrowers[] = $create([
                'o:resource_class' => $conceptClass,
                'dcterms:title' => [$literal('dcterms:title', $label)],
                'skos:prefLabel' => [$literal('skos:prefLabel', $label)],
                'skos:inScheme' => [$resource('skos:inScheme', $scheme->id())],
                'skos:broader' => [$resource('skos:broader', $top->id())],
            ]);
        }
        return [$scheme, $top, $narrowers];
    }

    /**
     * A thesaurus kept as items, not converted into concepts, is listed too.
     */
    public function testBrowseItemsOfScheme(): void
    {
        [$scheme] = $this->createThesaurusOfItems();
        $this->assertBrowseLists($scheme->id(), ['Zz Europe', 'Zz France', 'Zz Italy']);
    }

    /**
     * The data type of a thesaurus of items accepts its terms, that are items.
     */
    public function testDataTypeOfThesaurusOfItems(): void
    {
        [$scheme, $top] = $this->createThesaurusOfItems();
        $propertyId = $this->getServiceLocator()->get('Common\EasyMeta')->propertyId('dcterms:subject');
        $item = $this->api()->create('items', ['dcterms:subject' => [
            ['type' => 'thesaurus:' . $scheme->id(), 'property_id' => $propertyId, 'value_resource_id' => $top->id()],
        ]])->getContent();
        $this->createdResources[] = ['type' => 'items', 'id' => $item->id()];
        $this->assertSame($top->id(), $item->value('dcterms:subject')->valueResource()->id());
        $this->assertSame('thesaurus:' . $scheme->id(), $item->value('dcterms:subject')->type());
    }

    /**
     * The structure of a thesaurus of items is saved in its skos values, with
     * the order of the siblings.
     */
    public function testStructureOfThesaurusOfItemsIsSaved(): void
    {
        [$scheme, $europe, [$france, $italy]] = $this->createThesaurusOfItems();

        // Italy moves before France, and France becomes a top concept, first.
        $jstree = [
            ['id' => $france->id(), 'parent' => '#'],
            ['id' => $europe->id(), 'parent' => '#'],
            ['id' => $italy->id(), 'parent' => $europe->id()],
        ];
        $this->postStructure($scheme->id(), $jstree);

        $api = $this->api();
        $resourceIds = fn ($resourceId, $term) => array_map(
            fn ($value) => $value->valueResource()->id(),
            $api->read('items', $resourceId)->getContent()->value($term, ['all' => true])
        );
        $this->assertSame([$france->id(), $europe->id()], $resourceIds($scheme->id(), 'skos:hasTopConcept'));
        $this->assertSame([$scheme->id()], $resourceIds($france->id(), 'skos:topConceptOf'));
        $this->assertSame([], $resourceIds($france->id(), 'skos:broader'));
        $this->assertSame([$italy->id()], $resourceIds($europe->id(), 'skos:narrower'));

        // A new service, since the shared one keeps the previous structure.
        $thesaurus = $this->getServiceLocator()->build('Thesaurus\Thesaurus');
        $this->assertSame(
            [$france->id(), $europe->id(), $italy->id()],
            array_keys($thesaurus($scheme->id())->flatTree())
        );
    }

    /**
     * The order of the siblings of a thesaurus of items is saved.
     */
    public function testOrderOfSiblingsOfThesaurusOfItemsIsSaved(): void
    {
        [$scheme, $europe, [$france, $italy]] = $this->createThesaurusOfItems();

        $jstree = [
            ['id' => $europe->id(), 'parent' => '#'],
            ['id' => $italy->id(), 'parent' => $europe->id()],
            ['id' => $france->id(), 'parent' => $europe->id()],
        ];
        $this->postStructure($scheme->id(), $jstree);

        // A new service, since the shared one keeps the previous structure.
        $thesaurus = $this->getServiceLocator()->build('Thesaurus\Thesaurus');
        $this->assertSame(
            [$europe->id(), $italy->id(), $france->id()],
            array_keys($thesaurus($scheme->id())->flatTree())
        );
    }

    /**
     * Save a structure like the page "Structure", with the job of the page.
     *
     * @param array $jstree The ordered nodes with the keys "id" and "parent".
     */
    protected function postStructure(int $schemeId, array $jstree): void
    {
        $structure = [];
        foreach ($jstree as $node) {
            $structure[(int) $node['id']] = [
                'parent' => $node['parent'] === '#' ? null : (int) $node['parent'],
                'remove' => false,
            ];
        }
        $this->runJob(\Thesaurus\Job\UpdateStructure::class, ['scheme' => $schemeId, 'structure' => $structure]);
        $this->assertNull($this->lastJobException);
    }

    protected function assertBrowseLists(int $schemeId, array $titles): void
    {
        $this->dispatch('/admin/thesaurus/' . $schemeId . '/browse');
        $this->assertResponseStatusCode(200);
        $this->assertQueryCount('table.tablesaw tbody tr', count($titles));
        $body = $this->getResponse()->getContent();
        foreach ($titles as $title) {
            $this->assertStringContainsString($title, $body);
        }
    }
}
