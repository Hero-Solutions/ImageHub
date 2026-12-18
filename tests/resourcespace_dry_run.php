<?php
// php tests/resourcespace_dry_run.php (pdo_sqlite, sqlite3). Both remote services are fixtures.
namespace Phpoaipmh;

final class Endpoint
{
    public static function build(string $url): self
    {
        if ($url !== 'https://datahub.invalid/oai') {
            throw new \LogicException('Unexpected Datahub URL');
        }
        return new self();
    }

    public function listRecords(string $prefix): iterable
    {
        global $harvests;
        ++$harvests;
        yield simplexml_load_string(<<<XML
            <record><header><identifier>record-42</identifier></header><metadata>
            <lido:lido xmlns:lido="urn:lido">
                <lido:workID>INV-1</lido:workID>
                <lido:title>Café "Oostende"&#10;Detail, links</lido:title>
                <lido:copyright>© SABAM Belgium 2025, Studio Test</lido:copyright>
                <lido:keywords>Blue,Red</lido:keywords>
                <lido:medium>Oil</lido:medium>
                <lido:notes>A &amp; B</lido:notes>
                <lido:start>1862</lido:start><lido:end>1872</lido:end>
            </lido:lido></metadata></record>
            XML, 'SimpleXMLElement', LIBXML_NONET);
    }
}

namespace App\ResourceSpace;

use App\Command\DatahubToResourceSpaceCommand;
use App\Command\GenerateIIIFManifestsCommand;
use App\Entity\{DatahubData, ImageDimensions, ResourceData, IIIfManifest, IIIfManifestV2, TmpIIIfManifest, TmpIIIfManifestV2};
use Doctrine\DBAL\{Connection, DriverManager};
use Doctrine\ORM\{EntityManager, ORMSetup};
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

require dirname(__DIR__) . '/vendor/autoload.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function file_get_contents(string $url): string
{
    global $fields, $writes, $reads, $dryRun, $readOnly;
    check(str_starts_with($url, 'https://rs.invalid/api/?'), 'Unexpected endpoint');
    parse_str(parse_url($url, PHP_URL_QUERY), $args);
    if ($args['function'] === 'do_search') {
        $reads[] = 'search';
        return '[{"ref":42,"file_extension":"tif","file_checksum":"sample"}]';
    }
    if ($args['function'] === 'get_resource_field_data') {
        $reads[] = 'fields';
        return json_encode(array_map(fn ($name, $value) => compact('name', 'value'), array_keys($fields), $fields));
    }
    check(!$dryRun && !$readOnly && $args['function'] === 'update_field', 'Unexpected ResourceSpace write');
    $writes[] = [(int) $args['param1'], $args['param2'], $args['param3']];
    return 'true';
}

// Translate only the MySQL table swaps so the full manifest command runs on isolated SQLite.
final class FixtureConnection extends Connection
{
    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        if (preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?(tmp_iiif_manifest(?:_v2)?) LIKE /', $sql, $m)) {
            return parent::executeStatement("CREATE TABLE IF NOT EXISTS $m[1] (id INTEGER PRIMARY KEY, data TEXT)");
        }
        if (str_starts_with($sql, 'TRUNCATE TABLE ')) {
            $sql = str_replace('TRUNCATE TABLE ', 'DELETE FROM ', $sql);
        }
        if (str_starts_with($sql, 'RENAME TABLE ')) {
            foreach (explode(', ', substr($sql, 13)) as $pair) {
                [$from, $to] = explode(' TO ', $pair);
                parent::executeStatement("ALTER TABLE $from RENAME TO $to");
            }
            return 0;
        }
        return parent::executeStatement($sql, $params, $types);
    }
}

$definition = [];
foreach (['workID' => 'id', 'title' => 'title', 'keywords' => 'keywords', 'medium' => 'medium',
          'copyright' => 'copyrightnoticeofart',
          'notes' => 'newfield', 'start' => 'earliestdate', 'end' => 'latestdate'] as $xpath => $field) {
    $definition[] = compact('field', 'xpath');
}
$params = [
    'resourcespace_api_url' => 'https://rs.invalid/api/', 'resourcespace_api_username' => 'test',
    'resourcespace_api_key' => 'fixture', 'resourcespace_manifest_field' => 'manifest',
    'resourcespace_annotations_url' => '', 'one_manifest_per_object' => true, 'store_datahub_metadata' => false,
    'datahub_url' => 'https://datahub.invalid', 'datahub_language' => 'nl', 'datahub_namespace' => 'lido',
    'datahub_metadataprefix' => 'lido', 'datahub_related_works_xpath' => 'relatedWorksWrap', 'exclude_relations' => [],
    'store_datahub_record_ids' => false, 'store_transcriptions' => false, 'transcription_fields' => [],
    'datahub_data_definition' => $definition, 'datahub_metadata_fields' => [],
    'public_use' => ['key' => 'usage', 'value' => 'public', 'public_folder' => 'public@', 'private_folder' => 'private@'],
    'recommended_for_publication' => ['key' => 'publish'], 'iiif_sort_number' => [], 'in_copyright' => [],
    'cantaloupe_url' => 'https://iiif.invalid/c/', 'cantaloupe_curl_opts' => [], 'service_url' => 'https://iiif.invalid/',
    'validate_manifests' => false, 'validator_url' => '', 'publishers' => [], 'placeholder_id' => 999,
    'iiif_versions' => [2, 3], 'iiif2_labels' => ['nl' => 'title'], 'iiif2_attribution' => 'publisher',
    'iiif_manifest_label' => ['nl' => 'title'], 'iiif_canvas_label' => ['nl' => 'title'],
    'iiif_rights_source' => 'rights', 'iiif_behavior' => 'behavior',
    'iiif_required_statement' => ['value' => []], 'iiif_metadata_fields' => [],
    'credit_line' => ['nl' => [
        'field' => 'credit_nl', 'title_field' => 'title', 'invnr' => 'Inv.',
        'sabam_suffix' => '',
        'photo' => 'Foto', 'photographer' => 'Fotograaf', 'suffix' => 'Museum',
    ]],
];
$fields = [
    'sourceinvnr' => 'INV-1', 'originalfilename' => 'test.tif', 'title' => 'Old', 'usage' => 'public', 'publish' => '1',
    'creatorofartworkobje' => 'Former creator', 'datecreatedofartwork' => '1862-01-01/1862-12-31',
    'copyrightnoticeofart' => '© SABAM Belgium 2025, Studio Test',
    'keywords' => 'red, BLUE', 'medium' => 'oil', 'manifest' => 'old-manifest',
];
$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => FixtureConnection::class]);
$em = new EntityManager($db, ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__) . '/src/Entity'], true, __DIR__));
(new SchemaTool($em))->createSchema(array_map(fn ($type) => $em->getClassMetadata($type), [
    ResourceData::class, DatahubData::class, ImageDimensions::class, IIIfManifest::class,
    IIIfManifestV2::class, TmpIIIfManifest::class, TmpIIIfManifestV2::class,
]));
$db->insert('image_dimensions', ['id' => 42, 'width' => 200, 'height' => 100, 'checksum' => 'sample']);
$root = __DIR__ . '/dry-run-' . bin2hex(random_bytes(6));
mkdir("$root/var", 0700, true);
mkdir("$root/public", 0700);
$logger = new NullLogger();
$title = "Café \"Oostende\"\nDetail, links";
try {
    foreach ([3, 2] as $version) {
        foreach ([[false, false], [true, false], [true, true], [false, true]] as [$dryRun, $readOnly]) {
            $reads = $writes = $logged = [];
            $harvests = 0;
            $bag = new ParameterBag(['main_iiif_version' => $version, 'resourcespace_read_only' => $readOnly] + $params);
            $sync = new DatahubToResourceSpaceCommand($bag, $em, $root);
            $sync->setLogger($logger);
            $generator = new GenerateIIIFManifestsCommand($bag, $em, $logger, $root);
            foreach (['datahub' => $sync, 'manifest' => $generator] as $source => $command) {
                $command->addOption('verbose', 'v');
                $output = new BufferedOutput();
                check($command->run(new ArrayInput(['--dry-run' => $dryRun]), $output) === 0, "Failed $source");
                if ($dryRun) {
                    $path = trim(strrchr(trim($output->fetch()), "\n"));
                    check(str_starts_with($path, "$root/var/resourcespace-$source-") && is_file($path), 'Missing report');
                    foreach (file($path) as $line) {
                        $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                        check($row['sourceinvnr'] === 'INV-1' && $row['source'] === $source, 'Wrong source');
                        check($row['old_value'] === ($fields[$row['field']] ?? null), 'Wrong current value');
                        $logged[] = [$row['resource_id'], $row['field'], $row['new_value']];
                    }
                }
            }
            check($harvests === 1 && $reads === ['search', 'fields', 'search'], 'Different read path');
            check($db->fetchOne("SELECT value FROM resource_data WHERE id = 42 AND name = 'title'") === $title, 'Local sync skipped');
            check(is_file("$root/public/import.iiif_manifests.sqlite"), 'SQLite export missing');
            unlink("$root/public/import.iiif_manifests.sqlite");
            foreach (['iiif_manifest', 'iiif_manifest_v2'] as $table) {
                check((int) $db->fetchOne("SELECT COUNT(*) FROM $table WHERE id = 42") === 1, 'Manifest not published');
            }
            if (!$dryRun && !$readOnly) {
                $expected = $writes;
                check(count($writes) === 6 && in_array([42, 'creatorofartworkobje', ''], $writes, true)
                    && in_array([42, 'credit_nl', "© SABAM Belgium 2025, Studio Test. $title. Inv. INV-1. Museum"], $writes, true)
                    && in_array([42, 'datecreatedofartwork', '1862-01-01/1872-12-31'], $writes, true)
                    && in_array([42, 'manifest', "https://iiif.invalid/$version/42/manifest.json"], $writes, true),
                    'Incorrect normal writes: ' . json_encode($writes));
            } else {
                check(!$writes, 'ResourceSpace was modified');
                check($logged === ($dryRun ? $expected : []), 'Report differs from normal writes');
            }
        }
    }
    check(count(glob("$root/var/*.jsonl")) === 8 && !glob("$root/var/*.part"), 'Incorrect report count');
} finally {
    foreach (glob("$root/var/resourcespace-*") as $report) {
        unlink($report);
    }
    foreach (glob("$root/public/*.sqlite") as $export) {
        unlink($export);
    }
    rmdir("$root/public");
    rmdir("$root/var");
    rmdir($root);
}
echo "Full sync and IIIF 2/3 dry runs match normal ResourceSpace writes.\n";
