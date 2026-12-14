<?php
// php tests/image_dimensions.php (pdo_sqlite). No Symfony kernel, live clients or application settings.
namespace App\ResourceSpace;

function file_get_contents(string $url): string
{
    global $fields, $checksum;
    parse_str(parse_url($url, PHP_URL_QUERY), $params);
    return match ($params['function']) {
        'do_search' => json_encode([['ref' => 2, 'file_extension' => 'tif', 'file_checksum' => $checksum]]),
        'get_resource_field_data' => json_encode(array_map(
            fn ($name, $value) => compact('name', 'value'), array_keys($fields), $fields
        )),
        default => throw new \RuntimeException('Unexpected ResourceSpace call'),
    };
}

namespace App\Command;

use App\Entity\ImageDimensions;
use App\Entity\ResourceData;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

require dirname(__DIR__) . '/vendor/autoload.php';

const CURLOPT_URL = 'url';
const CURLOPT_RETURNTRANSFER = 'returnTransfer';

function curl_init(): object { return new \stdClass(); }
function curl_setopt(object $handle, string $key, mixed $value): void { $handle->$key = $value; }
function curl_exec(object $handle): string
{
    global $requests, $response;
    $requests[] = $handle->url;
    return $response;
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new \RuntimeException($message);
    }
}

$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
$config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__) . '/src/Entity'], true, __DIR__);
$em = new EntityManager($db, $config);
(new SchemaTool($em))->createSchema([$em->getClassMetadata(ResourceData::class), $em->getClassMetadata(ImageDimensions::class)]);

$params = [
    'resourcespace_api_url' => 'https://rs.invalid/api/', 'resourcespace_read_only' => true,
    'resourcespace_api_username' => 'test', 'resourcespace_api_key' => 'fixture', 'resourcespace_manifest_field' => 'manifest',
    'cantaloupe_url' => 'https://iiif.invalid/c/iiif/2/', 'cantaloupe_curl_opts' => [],
    'public_use' => ['key' => 'clearedforusage', 'value' => 'Public use', 'public_folder' => 'public@', 'private_folder' => 'private@'],
    'datahub_url' => 'https://datahub.invalid', 'datahub_language' => 'nl', 'datahub_namespace' => 'lido',
    'datahub_metadataprefix' => 'lido', 'datahub_related_works_xpath' => '', 'exclude_relations' => [],
    'store_datahub_record_ids' => false, 'store_transcriptions' => false, 'transcription_fields' => [],
    'datahub_data_definition' => [], 'datahub_metadata_fields' => [], 'credit_line' => [],
    'recommended_for_publication' => [], 'iiif_sort_number' => [], 'in_copyright' => [],
    'iiif2_labels' => [], 'iiif2_attribution' => 'attribution', 'iiif_manifest_label' => [], 'iiif_canvas_label' => [],
    'iiif_rights_source' => 'rights', 'iiif_behavior' => 'behavior', 'iiif_required_statement' => ['value' => []],
    'iiif_metadata_fields' => [],
];
$sync = function (array $settings = []) use ($params, $em): void {
    $command = new DatahubToResourceSpaceCommand(new ParameterBag($settings + $params), $em, __DIR__);
    $command->addOption('verbose', 'v');
    check($command->run(new ArrayInput(['rs_id' => '2']), new NullOutput()) === 0, 'Sync failed');
};

$requests = [];
$response = '{"width":7094,"height":5010}';
$checksum = 'original';
$fields = ['originalfilename' => '2.tif', 'sourceinvnr' => '', 'clearedforusage' => 'Public use'];
$sync();
$fields['generateiiifimage'] = '';
$sync(['require_generateiiifimage' => true]);
check($requests === [], 'Missing or empty field must skip Cantaloupe by default');

unset($fields['generateiiifimage']);
$kmska = ['require_generateiiifimage' => false];
$sync($kmska);
check($requests === ['https://iiif.invalid/c/iiif/2/public@2.tif/info.json'], 'Missing public image request');
$image = $em->find(ImageDimensions::class, 2);
check($image?->getWidth() === 7094 && $image->getHeight() === 5010, 'Dimensions were not stored');
$sync($kmska);
check(count($requests) === 1, 'Unchanged image was fetched again');

$checksum = 'updated';
$response = '{"error":"missing image"}';
$sync($kmska);
check(count($requests) === 2 && $em->find(ImageDimensions::class, 2)->getChecksum() === 'original',
    'An error response must not replace the cached dimensions');

unset($fields['clearedforusage']);
$fields['generateiiifimage'] = '1';
$response = '{"width":800,"height":600}';
$sync();
check(end($requests) === 'https://iiif.invalid/c/iiif/2/private@2.tif/info.json'
    && $em->find(ImageDimensions::class, 2)->getWidth() === 800, 'Default private image refresh failed');
echo "Image dimension checks passed.\n";
