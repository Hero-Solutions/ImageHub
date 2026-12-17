<?php
// php tests/artwork_dates.php (pdo_sqlite, sqlite3). Both remote services are fixtures.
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
        global $cases;
        foreach ($cases as $id => [$start, $end]) {
            yield simplexml_load_string(<<<XML
                <record><header><identifier>record-$id</identifier></header><metadata>
                <lido:lido xmlns:lido="urn:lido"><lido:descriptiveMetadata xml:lang="nl">
                <lido:objectIdentificationWrap><lido:repositoryWrap><lido:repositorySet>
                    <lido:workID lido:type="object-number">TEST-$id</lido:workID>
                </lido:repositorySet></lido:repositoryWrap></lido:objectIdentificationWrap>
                <lido:eventWrap><lido:eventSet><lido:event>
                    <lido:eventType><lido:term>production</lido:term></lido:eventType>
                    <lido:eventDate><lido:date>
                        <lido:earliestDate>$start</lido:earliestDate>
                        <lido:latestDate>$end</lido:latestDate>
                    </lido:date></lido:eventDate>
                </lido:event></lido:eventSet></lido:eventWrap>
                </lido:descriptiveMetadata></lido:lido></metadata></record>
                XML, 'SimpleXMLElement', LIBXML_NONET);
        }
    }
}

namespace App\ResourceSpace;

use App\Command\DatahubToResourceSpaceCommand;
use App\Entity\{DatahubData, ImageDimensions, ResourceData};
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\{EntityManager, ORMSetup};
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Yaml\Yaml;

require dirname(__DIR__) . '/vendor/autoload.php';

function file_get_contents(string $url): string
{
    global $fields, $writes;
    if (!str_starts_with($url, 'https://rs.invalid/api/?')) {
        throw new \LogicException('Unexpected ResourceSpace URL');
    }
    parse_str(parse_url($url, PHP_URL_QUERY), $args);
    if ($args['function'] === 'do_search') {
        return json_encode(array_map(fn ($ref) => ['ref' => $ref, 'file_extension' => 'tif', 'file_checksum' => 'test'], array_keys($fields)));
    }
    $id = $args['param1'];
    if ($args['function'] === 'get_resource_field_data') {
        $data = $fields[$id];
        return json_encode(array_map(fn ($name, $value) => compact('name', 'value'), array_keys($data), $data));
    }
    if ($args['function'] !== 'update_field' || $args['param2'] !== 'datecreatedofartwork') {
        throw new \LogicException('Unexpected ResourceSpace call');
    }
    $fields[$id]['datecreatedofartwork'] = $args['param3'];
    $writes[] = [$id, $args['param3']];
    return 'true';
}

// LIDO start, LIDO end, current ResourceSpace value, expected write (null means no write).
$cases = [
    1 => ['1862', '1872', '1862-01-01/1862-12-31', '1862-01-01/1872-12-31'],
    2 => ['1862', '1872', '1862-01-01,1872-12-31', null],
    3 => ['1862', '1872', '1862-01-01, 1872-12-31', null],
    4 => ['1862', '1872', '1862-01-01 / 1872-12-31', null],
    5 => ['1862', '1872', '1872-12-31,1862-01-01', '1862-01-01/1872-12-31'],
    6 => ['1862', '', '', '1862-01-01/1862-12-31'],
    7 => ['', '1872', '', '1872-01-01/1872-12-31'],
    8 => ['1862-04-10', '1872-02', '', '1862-04-10/1872-02-29'],
    9 => ['1900-02', '1900-02', '', '1900-02-01/1900-02-28'],
    10 => ['', '', '1862-01-01/1872-12-31', null],
    11 => ['1862', '1872-02-31', '1862-01-01/1872-12-31', null],
    12 => ['1872', '1862', '', null],
];
$expected = [];
foreach ($cases as $id => [, , $old, $new]) {
    $fields[$id] = ['sourceinvnr' => "TEST-$id", 'originalfilename' => "$id.tif", 'creatorofartworkobje' => '',
        'datecreatedofartwork' => $old];
    if ($new !== null) {
        $expected[] = [(string) $id, $new];
    }
}

$definition = Yaml::parse(\file_get_contents(dirname(__DIR__) . '/config/imagehub.yaml.sample'))['parameters']['datahub_data_definition'];
$params = [
    'resourcespace_api_url' => 'https://rs.invalid/api/', 'resourcespace_api_username' => 'test',
    'resourcespace_api_key' => 'fixture', 'resourcespace_manifest_field' => 'manifest',
    'cantaloupe_url' => 'https://iiif.invalid/', 'cantaloupe_curl_opts' => [], 'public_use' => [],
    'datahub_url' => 'https://datahub.invalid', 'datahub_language' => 'nl', 'datahub_namespace' => 'lido',
    'datahub_metadataprefix' => 'lido', 'datahub_related_works_xpath' => 'relatedWorksWrap', 'exclude_relations' => [],
    'store_datahub_record_ids' => false, 'store_transcriptions' => false, 'transcription_fields' => [],
    'datahub_data_definition' => array_intersect_key($definition, array_flip(['id', 'earliest_date', 'latest_date'])),
    'datahub_metadata_fields' => [], 'credit_line' => [], 'recommended_for_publication' => [], 'iiif_sort_number' => [],
    'in_copyright' => [], 'iiif2_labels' => [], 'iiif2_attribution' => 'attribution', 'iiif_manifest_label' => [],
    'iiif_canvas_label' => [], 'iiif_rights_source' => 'rights', 'iiif_behavior' => 'behavior',
    'iiif_required_statement' => ['value' => []], 'iiif_metadata_fields' => [],
];
$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
$em = new EntityManager($db, ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__) . '/src/Entity'], true, __DIR__));
(new SchemaTool($em))->createSchema(array_map(fn ($type) => $em->getClassMetadata($type),
    [ResourceData::class, ImageDimensions::class, DatahubData::class]));

$root = __DIR__ . '/dates-' . bin2hex(random_bytes(6));
mkdir("$root/public", 0700, true);
try {
    foreach (['read-only' => [], 'correction' => $expected, 'repeat' => []] as $pass => $wanted) {
        $writes = [];
        $params['resourcespace_read_only'] = $pass === 'read-only';
        $command = new DatahubToResourceSpaceCommand(new ParameterBag($params), $em, $root);
        $command->addOption('verbose', 'v');
        if ($command->run(new ArrayInput([]), new NullOutput()) !== 0 || $writes !== $wanted) {
            throw new \RuntimeException("Unexpected date writes ($pass): " . json_encode($writes));
        }
    }
} finally {
    $file = "$root/public/new_import.transcriptions.sqlite";
    if (is_file($file)) {
        unlink($file);
    }
    rmdir("$root/public");
    rmdir($root);
}
echo "Artwork dates, both ResourceSpace separators and repeat sync passed.\n";
