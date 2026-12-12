<?php
// php tests/resourcespace_read_only.php. Intercept the API client without booting Symfony.
namespace App\ResourceSpace;

use App\Command\CsvToResourceSpaceCommand;
use App\Command\FtpToResourceSpaceCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

require dirname(__DIR__) . '/vendor/autoload.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new \RuntimeException($message);
    }
}

function file_get_contents(string $url, ...$options): string
{
    global $requests;
    check(str_starts_with($url, 'https://rs.invalid/api/?'), 'Unexpected API endpoint');
    [$query, $signature] = explode('&sign=', parse_url($url, PHP_URL_QUERY));
    check(str_starts_with($query, 'user=test%40example.invalid&function='), 'Changed API username encoding');
    check(hash('sha256', 'fixture' . $query) === $signature, 'Invalid API signature');
    parse_str($query, $params);
    $requests[] = $params;
    return match ($params['function']) {
        'do_search' => '[{"ref":42,"file_extension":"tif","file_checksum":"sample"}]',
        'get_resource_field_data' => '[
            {"name":"sourceinvnr","value":"tg:kmska:42"},
            {"name":"originalfilename","value":"test.tif"},
            {"name":"transcription","value":"One &amp; two"},
            {"name":"rights","value":"public"},
            {"name":"publish","value":"1"},
            {"name":"title","value":"Old title"}
        ]',
        'get_resource_path' => '"https://rs.invalid/42.xml"',
        'create_resource' => '42',
        'update_field' => 'true',
        default => throw new \RuntimeException('Unexpected API function'),
    };
}

function expectBlocked(callable $operation): void
{
    try {
        $operation();
    } catch (\LogicException $e) {
        check(str_contains($e->getMessage(), 'read-only'), $e->getMessage());
        return;
    }
    throw new \RuntimeException('Expected ResourceSpace write protection');
}

$base = [
    'resourcespace_api_url' => 'https://rs.invalid/api/',
    'resourcespace_api_key' => 'fixture',
    'resourcespace_api_username' => 'test%40example.invalid',
];
$params = new ParameterBag(['resourcespace_read_only' => true] + $base);
$client = new ResourceSpace($params);
$requests = [];
check($client->getAllResources()[0]['ref'] === 42, 'Search failed');
check($client->getResourceSpaceData(42)['sourceinvnr'] === 'tg:kmska:42', 'Metadata read failed');
check($client->getResourcePath(42, 'xml') === 'https://rs.invalid/42.xml' && $requests[2]['generate'] === '0', 'Path read failed');
expectBlocked(fn () => $client->updateField(42, 'title', 'test'));
expectBlocked(fn () => $client->createResource('fixture.tif'));
// Both commands must stop before opening, moving or deleting any input file.
expectBlocked(fn () => (new FtpToResourceSpaceCommand($params))->run(new ArrayInput([]), new NullOutput()));
expectBlocked(fn () => (new CsvToResourceSpaceCommand($params))->run(new ArrayInput(['csv' => 'unused.csv']), new NullOutput()));
check(count($requests) === 3, 'A blocked command contacted ResourceSpace');

foreach ([[], ['resourcespace_read_only' => false]] as $settings) {
    $normal = new ResourceSpace(new ParameterBag($settings + $base));
    check($normal->updateField(42, 'title', 'A & B') === 'true', 'Update failed');
    check(end($requests)['param3'] === 'A & B', 'The field value changed');
    check($normal->createResource('fixture.tif') === '42', 'Upload failed');
}
echo "ResourceSpace read-only and normal access passed.\n";
