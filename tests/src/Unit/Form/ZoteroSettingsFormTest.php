<?php

namespace Drupal\Tests\zotero_integration\Unit\Form;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use Drupal\zotero_integration\Form\ZoteroSettingsForm;
use Drupal\zotero_integration\ZoteroApiClient;
use Symfony\Component\HttpFoundation\Response;

/**
 * @coversDefaultClass \Drupal\zotero_integration\Form\ZoteroSettingsForm
 * @group zotero_integration
 */
class ZoteroSettingsFormTest extends UnitTestCase {

  protected ContainerBuilder $container;

  protected function setUp(): void {
    parent::setUp();
    $this->container = new ContainerBuilder();
    \Drupal::setContainer($this->container);
    new Settings([]);
    $client = $this->createMock(ZoteroApiClient::class);
    $client->method('getCollections')->willReturn([]);
    $this->container->set('zotero_integration.api_client',$client);
  }

  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  // ---------------------------------------------------------------------
  // Hilfsmethoden
  // ---------------------------------------------------------------------

  protected function buildFormObject(array $config = [], ?ConfigFactoryInterface $factory = NULL): ZoteroSettingsForm {
    $factory ??= $this->getConfigFactoryStub(['zotero_integration.settings' => $config]);
    $form_object = new ZoteroSettingsForm($factory, $this->createMock(TypedConfigManagerInterface::class));
    $form_object->setStringTranslation($this->getStringTranslationStub());
    return $form_object;
  }

  protected function fileSystemReturning(bool $result): FileSystemInterface {
    $file_system = $this->createMock(FileSystemInterface::class);
    $file_system->method('prepareDirectory')->willReturn($result);
    return $file_system;
  }

  protected function fileSystemThatMustNotBeUsed(): FileSystemInterface {
    $file_system = $this->createMock(FileSystemInterface::class);
    $file_system->expects($this->never())->method('prepareDirectory');
    return $file_system;
  }
  protected function toggleSync(
    bool $current,
    bool $expected,
    string $message,
  ): void {
    $config = $this->createMock(Config::class);

    $config->expects($this->once())
      ->method('get')
      ->with('sync_enabled')
      ->willReturn($current);

    $config->expects($this->once())
      ->method('set')
      ->with('sync_enabled', $expected)
      ->willReturnSelf();

    $config->expects($this->once())
      ->method('save')
      ->willReturnSelf();

    $factory = $this->createMock(
      ConfigFactoryInterface::class
    );

    $factory->method('getEditable')
      ->willReturn($config);

    $factory->method('get')
      ->willReturn($config);

    $messenger = $this->createMock(
      MessengerInterface::class
    );

    $messenger->expects($this->once())
      ->method('addStatus')
      ->with($this->callback(
        static fn ($value) => (string) $value === $message
      ))
      ->willReturnSelf();

    $this->container->set('messenger', $messenger);

    $form_object = $this->buildFormObject([], $factory);

    $form = [];
    $form_state = new FormState();

    $form_object->toggleSyncSubmit($form, $form_state);

    $this->assertTrue($form_state->isRebuilding());
  }
  /**
   * Führt validateForm() aus und liefert die Fehler (Feldname => Meldung).
   */
  protected function validate(array $values): array {
    $form_object = $this->buildFormObject();
    $form = [];
    $form_state = new FormState();
    $form_state->setValues($values + [
      'output_mode' => 'bibtex',
      'bibtex_directory' => 'public://zotero',
      'bibtex_filename' => 'library.bib',
    ]);
    $form_state->setCompleteForm($form);
    $form_object->validateForm($form, $form_state);
    return $form_state->getErrors();
  }

  protected function buildFormArray(array $config): array {
    return $this->buildFormObject($config)->buildForm([], new FormState());
  }

  protected function allValues(array $overrides = []): array {
    return $overrides + [
      'library_type' => 'group',
      'library_id' => ' 123 ',
      'collection_key' => '',
      'api_key' => ' secret ',
      'style' => 'apa',
      'locale' => 'de-DE',
      'item_limit' => '25',
      'cache_max_age' => '3600',
      'output_mode' => 'block',
      'bibtex_directory' => 'public://zotero',
      'bibtex_filename' => 'library.bib',
    ];
  }

  /**
   * Führt submitForm() aus; gespeicherte Werte landen in $saved.
   */
  protected function submit(array $values, array &$saved): void {
    $config = $this->createMock(Config::class);
    $config->method('set')->willReturnCallback(function ($key, $value) use (&$saved, $config) {
      $saved[$key] = $value;
      return $config;
    });

    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('getEditable')->willReturn($config);
    $factory->method('get')->willReturn($config);

    $invalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
    $invalidator->expects($this->once())->method('invalidateTags')->with(['zotero_integration']);
    $this->container->set('cache_tags.invalidator', $invalidator);
    $this->container->set('messenger', $this->createMock(MessengerInterface::class));

    $form_object = $this->buildFormObject([], $factory);
    $form = [];
    $form_state = new FormState();
    $form_state->setValues($values);
    $form_state->setCompleteForm($form);
    $form_object->submitForm($form, $form_state);
  }

  // ---------------------------------------------------------------------
  // validateForm()
  // ---------------------------------------------------------------------

  public function testBlockModeSkipsAllFileChecks(): void {
    $this->container->set('file_system', $this->fileSystemThatMustNotBeUsed());

    $errors = $this->validate([
      'output_mode' => 'block',
      'bibtex_directory' => 'kaputt',
      'bibtex_filename' => 'x',
    ]);

    $this->assertSame([], $errors);
  }

  public function testValidBibtexSettingsPass(): void {
    $this->container->set('file_system', $this->fileSystemReturning(TRUE));

    $this->assertSame([], $this->validate([]));
  }

  public function testInvalidFilenamesAreRejected(): void {
    $this->container->set('file_system', $this->fileSystemReturning(TRUE));

    $invalid = ['', 'library', 'library.txt', 'my file.bib', 'sub/library.bib', '../library.bib', 'library.bib.exe', 'bib', '.bib'];
    foreach ($invalid as $filename) {
      $errors = $this->validate(['bibtex_filename' => $filename]);
      $this->assertArrayHasKey('bibtex_filename', $errors, "Der Dateiname \"$filename\" muss abgelehnt werden.");
    }
  }

  public function testValidFilenamesAreAccepted(): void {
    $this->container->set('file_system', $this->fileSystemReturning(TRUE));

    // Der letzte Name hat Leerzeichen, die beim Prüfen entfernt werden.
    $valid = ['library.bib', 'zotero_export-2026.bib', 'A.B.bib', ' library.bib '];
    foreach ($valid as $filename) {
      $errors = $this->validate(['bibtex_filename' => $filename]);
      $this->assertArrayNotHasKey('bibtex_filename', $errors, "Der Dateiname \"$filename\" muss erlaubt sein.");
    }
  }

  public function testInvalidDirectoriesAreRejected(): void {
    // Bei diesen Eingaben darf das Dateisystem gar nicht erst befragt werden.
    $this->container->set('file_system', $this->fileSystemThatMustNotBeUsed());

    $invalid = ['', 'zotero', 'temporary://zotero', 'http://example.org/x', 'public://../zotero', 'private://../../etc', '/var/www/files'];
    foreach ($invalid as $directory) {
      $errors = $this->validate(['bibtex_directory' => $directory]);
      $this->assertArrayHasKey('bibtex_directory', $errors, "Das Verzeichnis \"$directory\" muss abgelehnt werden.");
    }
  }

  public function testPrivateDirectoryRequiresPrivateFilePath(): void {
    new Settings([]);
    $this->container->set('file_system', $this->fileSystemThatMustNotBeUsed());

    $errors = $this->validate(['bibtex_directory' => 'private://zotero']);

    $this->assertArrayHasKey('bibtex_directory', $errors);
  }

  public function testPrivateDirectoryWorksWhenPrivatePathIsConfigured(): void {
    new Settings(['file_private_path' => '/var/private']);
    $this->container->set('file_system', $this->fileSystemReturning(TRUE));

    $errors = $this->validate(['bibtex_directory' => 'private://zotero']);

    $this->assertSame([], $errors);
  }

  public function testUnwritableDirectoryIsRejected(): void {
    $this->container->set('file_system', $this->fileSystemReturning(FALSE));

    $errors = $this->validate(['bibtex_directory' => 'public://zotero']);

    $this->assertArrayHasKey('bibtex_directory', $errors);
    $this->assertArrayNotHasKey('bibtex_filename', $errors);
  }

  public function testDirectoryIsTrimmedAndPreparedWithCreateFlag(): void {
    $file_system = $this->createMock(FileSystemInterface::class);
    $file_system->expects($this->once())
      ->method('prepareDirectory')
      ->with('public://zotero', FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)
      ->willReturn(TRUE);
    $this->container->set('file_system', $file_system);

    $errors = $this->validate(['bibtex_directory' => '  public://zotero  ']);

    $this->assertSame([], $errors);
  }

  public function testBothFieldsCanFailTogether(): void {
    $this->container->set('file_system', $this->fileSystemThatMustNotBeUsed());

    $errors = $this->validate(['bibtex_directory' => 'zotero', 'bibtex_filename' => 'x']);

    $this->assertArrayHasKey('bibtex_directory', $errors);
    $this->assertArrayHasKey('bibtex_filename', $errors);
  }

  // ---------------------------------------------------------------------
  // buildForm()
  // ---------------------------------------------------------------------

  public function testBuildFormDefaultsToBlockMode(): void {
    $form = $this->buildFormArray([]);

    $this->assertSame('radios', $form['output_mode']['#type']);
    $this->assertSame('block', $form['output_mode']['#default_value']);
    $this->assertSame(['block', 'entity'], array_keys($form['output_mode']['#options']));
    //$this->assertSame('private://zotero', $form['bibtex']['bibtex_directory']['#default_value']);
    //$this->assertSame('library.bib', $form['bibtex']['bibtex_filename']['#default_value']);
  }

  public function testBuildFormReadsStoredEntityMode(): void {
    $form = $this->buildFormArray(['output_mode' => 'entity',]);
    $this->assertSame('entity',$form['output_mode']['#default_value']);
  }

  // public function testBibtexFieldsAreOnlyVisibleInBibtexMode(): void {
  //   $form = $this->buildFormArray([]);

  //   $this->assertSame('details', $form['bibtex']['#type']);
  //   $this->assertSame(
  //     ['value' => 'bibtex'],
  //     $form['bibtex']['#states']['visible'][':input[name="output_mode"]']
  //   );
  // }

  public function testBibtexModeIsNotSelectable(): void {
    $form = $this->buildFormArray([]);
    $this->assertArrayNotHasKey('bibtex',$form['output_mode']['#options']);
    $this->assertArrayNotHasKey('bibtex', $form);
  }
  public function testTestButtonKeepsItsSubmitHandlers(): void {
    $form = $this->buildFormArray([]);

    $this->assertSame(['::submitForm', '::testConnectionSubmit'], $form['actions']['test']['#submit']);
  }

  // ---------------------------------------------------------------------
  // submitForm()
  // ---------------------------------------------------------------------

  public function testSubmitSavesBibtexSettings(): void {
    $saved = [];
    $this->submit($this->allValues([
      'output_mode' => 'bibtex',
      'bibtex_directory' => '  public://export  ',
      'bibtex_filename' => ' zotero.bib ',
    ]), $saved);

    $this->assertSame('bibtex', $saved['output_mode']);
    $this->assertSame('public://export', $saved['bibtex_directory']);
    $this->assertSame('zotero.bib', $saved['bibtex_filename']);
    // Die bisherigen Felder werden weiterhin bereinigt.
    $this->assertSame('123', $saved['library_id']);
    $this->assertSame('secret', $saved['api_key']);
    $this->assertSame(25, $saved['item_limit']);
  }

  public function testSubmitFallsBackToDefaultsForEmptyBibtexFields(): void {
    $saved = [];
    $this->submit($this->allValues([
      'bibtex_directory' => '',
      'bibtex_filename' => '   ',
    ]), $saved);

    $this->assertSame('private://zotero', $saved['bibtex_directory']);
    $this->assertSame('library.bib', $saved['bibtex_filename']);
  }

  public function testSubmitSavesBlockMode(): void {
    $saved = [];
    $this->submit($this->allValues(['output_mode' => 'block']), $saved);

    $this->assertSame('block', $saved['output_mode']);
  }
    public function testBuildFormHasDownloadButtonWithoutValidation(): void {
    $form = $this->buildFormArray([]);

    $this->assertSame(['::downloadBibtexSubmit'], $form['actions']['download']['#submit']);
    $this->assertSame([], $form['actions']['download']['#limit_validation_errors']);
  }

  public function testDownloadButtonReturnsBibtexAsAttachment(): void {
    $bibtex = "@article{a2020,\n\ttitle = {T},\n}\n";
    $client = $this->createMock(ZoteroApiClient::class);
    $client->expects($this->once())->method('fetchBibtex')->willReturn([
      'status' => 'ok',
      'bibtex' => $bibtex,
      'version' => 7,
      'count' => 1,
      'skipped' => 0,
      'renamed' => [],
      'message' => '',
    ]);
    $this->container->set('zotero_integration.api_client', $client);

    $form = [];
    $form_state = new FormState();
    $this->buildFormObject()->downloadBibtexSubmit($form, $form_state);

    $response = $form_state->getResponse();
    $this->assertInstanceOf(Response::class, $response);
    $this->assertSame($bibtex, $response->getContent());
    $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
    $this->assertStringContainsString('.bib', $response->headers->get('Content-Disposition'));
    $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
  }

  public function testDownloadButtonShowsErrorAndSendsNoFile(): void {
    $client = $this->createMock(ZoteroApiClient::class);
    $client->method('fetchBibtex')->willReturn([
      'status' => 'error',
      'bibtex' => '',
      'version' => 0,
      'count' => 0,
      'skipped' => 0,
      'renamed' => [],
      'message' => 'HTTP 403 Forbidden',
    ]);
    $this->container->set('zotero_integration.api_client', $client);

    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->once())->method('addError');
    $this->container->set('messenger', $messenger);

    $form = [];
    $form_state = new FormState();
    $this->buildFormObject()->downloadBibtexSubmit($form, $form_state);

    $this->assertNull($form_state->getResponse());
  }
  public function testSubmitSavesEntityMode(): void {
    $saved = [];
    $this->submit($this->allValues(['output_mode' => 'entity',]),$saved);
    $this->assertSame('entity',$saved['output_mode']);
  }
  public function testEntityModeSkipsAllFileChecks(): void {
    $this->container->set('file_system',$this->fileSystemThatMustNotBeUsed());
    $errors = $this->validate([
      'output_mode' => 'entity',
      'bibtex_directory' => 'kaputt',
      'bibtex_filename' => 'x',
    ]);
    $this->assertSame([], $errors);
  }
  // ---------------------------------------------------------------------
  // toggleSyncSubmit()
  // ---------------------------------------------------------------------
  public function testSyncButtonStartsSynchronization(): void {
    $form = $this->buildFormArray(['sync_enabled' => FALSE,]);
    $this->assertSame(
      'Synchronisation starten',
      (string) $form['actions']['sync']['#value']
    );
  }
  public function testSyncButtonStopsSynchronization(): void {
      $form = $this->buildFormArray(['sync_enabled' => TRUE,]);
      $this->assertSame(
        'Synchronisation stoppen',
        (string) $form['actions']['sync']['#value']
      );
    }
  public function testSyncButtonHasCorrectSubmitHandler(): void {
    $form = $this->buildFormArray([]);
    $this->assertSame(['::toggleSyncSubmit'],$form['actions']['sync']['#submit']);
    $this->assertSame([],$form['actions']['sync']['#limit_validation_errors']);
  }
  public function testToggleSyncEnablesSynchronization(): void {
    $this->toggleSync(FALSE,TRUE,'Automatische Synchronisation aktiviert.');
  }
  public function testToggleSyncDisablesSynchronization(): void {
    $this->toggleSync(TRUE,FALSE,'Automatische Synchronisation deaktiviert.');
  }
  // ---------------------------------------------------------------------
  // Collection Dropdown
  // ---------------------------------------------------------------------
  public function testCollectionFieldIsSelect(): void {
    $form = $this->buildFormArray([]);
    $this->assertSame('select',$form['collection_key']['#type']);
    $this->assertArrayHasKey('',$form['collection_key']['#options']);
    $this->assertCount(1,$form['collection_key']['#options']);
    $this->assertSame('',$form['collection_key']['#default_value']);
  }
  public function testCollectionOptionsContainZoteroCollections(): void {
    $client = $this->createMock(ZoteroApiClient::class);

    $client->expects($this->once())
      ->method('getCollections')
      ->willReturn([
        'ABCD1234' => [
          'name' => 'Publikationen',
          'depth' => 0,
        ],
        'EFGH5678' => [
          'name' => '2026',
          'depth' => 1,
        ],
        'IJKL9012' => [
          'name' => 'Artikel',
          'depth' => 2,
        ],
      ]);

    $this->container->set(
      'zotero_integration.api_client',
      $client
    );

    $form = $this->buildFormArray([
      'library_id' => '123',
      'collection_key' => 'EFGH5678',
    ]);

    $options = $form['collection_key']['#options'];

    $this->assertSame(
      'Publikationen',
      $options['ABCD1234']
    );

    $this->assertSame(
      '— 2026',
      $options['EFGH5678']
    );

    $this->assertSame(
      '— — Artikel',
      $options['IJKL9012']
    );

    $this->assertSame(
      'EFGH5678',
      $form['collection_key']['#default_value']
    );
  }
  public function testCollectionSelectionIsPreserved(): void {
  $form = $this->buildFormArray([
    'library_id' => '123',
    'collection_key' => 'ABCD1234',
  ]);

  $this->assertArrayHasKey(
    'ABCD1234',
    $form['collection_key']['#options']
  );

  $this->assertSame(
    'ABCD1234',
    $form['collection_key']['#default_value']
  );
}
  public function testSubmitSavesSelectedCollection(): void {
    $saved = [];

    $this->submit(
      $this->allValues([
        'collection_key' => 'ABCD1234',
      ]),
      $saved
    );

    $this->assertSame(
      'ABCD1234',
      $saved['collection_key']
    );
  }
}