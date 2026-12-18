<?php

namespace App\ResourceSpace;

use App\Utils\StringUtil;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

class ResourceSpace
{
    private const READ_FUNCTIONS = ['do_search', 'get_resource_field_data', 'get_resource_path'];

    public readonly bool $readOnly;
    private string $apiUrl;
    private string $apiUsername;
    private string $apiKey;

    public function __construct(ParameterBagInterface $parameterBag, private readonly ?FieldUpdateLog $dryRun = null)
    {
        $readOnly = $parameterBag->has('resourcespace_read_only') ? $parameterBag->get('resourcespace_read_only') : false;
        if (!is_bool($readOnly)) {
            throw new \InvalidArgumentException('resourcespace_read_only must be a boolean.');
        }
        $this->readOnly = $readOnly || $dryRun !== null;

        // Make sure the API URL does not end with a '?' character
        $this->apiUrl = rtrim($parameterBag->get('resourcespace_api_url'), '?');
        $this->apiUsername = $parameterBag->get('resourcespace_api_username');
        $this->apiKey = $parameterBag->get('resourcespace_api_key');
    }

    public function requireWriteAccess(): void
    {
        if ($this->readOnly) {
            throw new \LogicException('ResourceSpace is configured as read-only.');
        }
    }

    public function generateCreditLines($creditLineDefinition, $resourceSpaceData, &$datahubData): void
    {
        foreach($creditLineDefinition as $languge => $definition) {
            $creditLine = array();

            if(array_key_exists('creatorofartworkobje', $datahubData) && !empty($datahubData['creatorofartworkobje'])) {
                $creditLine[] = $datahubData['creatorofartworkobje'];
            }
            if(array_key_exists($definition['title_field'], $datahubData) && !empty($datahubData[$definition['title_field']])) {
                $creditLine[] = $datahubData[$definition['title_field']];
            }
            if(array_key_exists('sourceinvnr', $resourceSpaceData) && !empty($resourceSpaceData['sourceinvnr'])) {
                $creditLine[] = $definition['invnr'] . ' ' . $resourceSpaceData['sourceinvnr'];
            }

            $photographer = $this->getPhotographerInfo($resourceSpaceData, $definition['photo'], $definition['photographer']);
            if(!empty($photographer)) {
                $creditLine[] = $photographer;
            }

            $prefix = '';
            $suffix = $definition['suffix'];

            if(array_key_exists('copyrightnoticeofart', $datahubData) && !empty($datahubData['copyrightnoticeofart'])) {
                $copyright = $datahubData['copyrightnoticeofart'];
                if(str_contains($copyright, 'CC0')) {
                    $suffix .= ' (CC0)';
                } else if(strtolower(trim($copyright)) === 'public domain' || strtolower(trim($copyright)) === 'publiek domein') {
                    $suffix .= ' (' . $copyright . ')';
                } else {
                    $prefix = $copyright;
                    if (str_contains($copyright, 'SABAM') && !empty($definition['sabam_suffix'])) {
                        $prefix .= ' ' . $definition['sabam_suffix'];
                    }
                    $prefix .= str_ends_with($prefix, '.') ? ' ' : '. ';
                }
            }

            if(!empty($prefix) || !empty($creditLine)) {
                $suffix = '. ' . $suffix;
            }

            $datahubData[$definition['field']] = $prefix . implode('. ', $creditLine) . $suffix;
        }
    }

    public function getPhotographerInfo($data, $photoTrans, $photographerTrans): string
    {
        $photo = null;
        if(array_key_exists('copyrightnoticeofima', $data)) {
            $photo = StringUtil::filterPhotographer($data['copyrightnoticeofima']);
            if($photo != null) {
                if(empty($photo) || strpos($photo, '©') !== false) {
                    $photo = null;
                }
            }
        }

        $photographer = null;
        if(array_key_exists('creditline', $data)) {
            $photographer = StringUtil::filterPhotographer($data['creditline']);
            if($photographer != null) {
                if(empty($photographer)) {
                    $photographer = null;
                }
            }
        }

        if($photographer === null) {
            if (array_key_exists('credit', $data)) {
                $photographer = StringUtil::filterPhotographer($data['credit']);
                if ($photographer != null) {
                    if (empty($photographer)) {
                        $photographer = null;
                    }
                }
            }
        }

        $photographerLine = '';
        if($photo != null || $photographer != null) {
            if($photo == $photographer || $photographer == null) {
                $photographerLine = $photoTrans . ': ' . str_replace('\n', '. ', $photo);
            } else if($photo == null) {
                $photographerLine = $photographerTrans . ': ' . str_replace('\n', '. ', $photographer);
            } else {
                $photographerLine = $photoTrans . ': ' . str_replace('\n', '. ', $photo) . '. ' . $photographerTrans . ': ' . str_replace('\n', '. ', $photographer);
            }
        }
        return $photographerLine;

    }

    public function getCurrentResourceSpaceData(): array
    {
        $resources = $this->getAllResources();
        $data = array();
        foreach($resources as $resource) {
            $data[$resource['ref']] = $this->getResourceSpaceData($resource['ref']);
        }

        return $data;
    }

    public function getResourceSpaceData($ref): array
    {
        $extracted = array();
        $currentData = $this->getResourceInfo($ref);
        if($currentData != null) {
            if(!empty($currentData)) {
                foreach($currentData as $field) {
                    $extracted[$field['name']] = $field['value'];
                }
            }
        }
        return $extracted;
    }

    public function getResourcePath($ref, $extension): mixed
    {
        $data = $this->doApiCall('get_resource_path', [
            'ref' => $ref, 'getfilepath' => 0, 'generate' => 0, 'extension' => $extension,
        ]);
        return json_decode($data);
    }

    public function getAllOriginalFilenames(): array
    {
        $resources = $this->getAllResources();
        $resourceIds = array();
        foreach($resources as $resource) {
            $filename = $this->getOriginalFilenameForId($resource['ref']);
            if($filename != null) {
                $resourceIds[$filename] = $resource['ref'];
            }
        }

        return $resourceIds;
    }

    public function getOriginalFilenameForId($id): ?string
    {
        $currentData = $this->getResourceInfo($id);
        if($currentData == null) {
            return null;
        }
        if(empty($currentData)) {
            return null;
        }
        return $this->getOriginalFilename($currentData);
    }

    public function getOriginalFilename($data): ?string
    {
        $filename = null;
        foreach($data as $field) {
            if($field['name'] == 'originalfilename') {
                $filename = StringUtil::stripExtension($field['value']);
                break;
            }
        }
        return $filename;
    }

    public function getAllResources(): mixed
    {
        # We need to supply something to param1, otherwise ResourceSpace returns a 500 (it's become a mandatory argument)
        $allResources = $this->doApiCall('do_search', ['search' => "\'\'"]);

        if ($allResources == 'Invalid signature') {
            echo 'Error: invalid ResourceSpace API key. Please paste the key found in the ResourceSpace user management into app/config/parameters.yml.' . PHP_EOL;
//            $this->logger->error('Error: invalid ResourceSpace API key. Please paste the key found in the ResourceSpace user management into app/config/parameters.yml.');
            exit(1);
        }

        return json_decode($allResources, true);
    }

    public function isPublicUse($data, $publicUse): bool
    {
        $public = false;
        if(!empty($publicUse)) {
            if (array_key_exists($publicUse['key'], $data)) {
                if(str_contains($data[$publicUse['key']], $publicUse['value'])) {
                    $public = true;
                }
            }
        }
        return $public;
    }

    public function isCheckboxChecked($data, $checkboxFieldDefinition): bool
    {
        $result = false;
        if(!empty($checkboxFieldDefinition)) {
            if (array_key_exists($checkboxFieldDefinition['key'], $data)) {
                if(!empty($data[$checkboxFieldDefinition['key']])) {
                    $result = true;
                }
            }
        }
        return $result;
    }

    public function getIIIFSortNumber($data, $iiifSortNumber): int
    {
        $sortNumber = -1;
        if(!empty($iiifSortNumber)) {
            if (array_key_exists($iiifSortNumber['key'], $data)) {
                if(!empty($data[$iiifSortNumber['key']])) {
                    $sortNumber = $data[$iiifSortNumber['key']];
                }
            }
        }
        return intval($sortNumber);
    }

    private function getResourceInfo($id): mixed
    {
        $data = $this->doApiCall('get_resource_field_data', ['param1' => $id]);
        return json_decode($data, true);
    }

    /** Return the exact update_field values, including intentional empty strings. */
    public function metadataChanges(array $current, array $proposed): array
    {
        $changes = [];
        foreach ($proposed as $field => $value) {
            $value = (string) $value;
            $old = (string) ($current[$field] ?? '');
            if ($field === 'datecreatedofartwork') {
                // Date order matters. ResourceSpace accepts the slash on write.
                [$value, $old] = str_replace([',', ' '], ['/', ''], [$value, $old]);
                if ($value !== $old) {
                    $changes[$field] = $value;
                }
            } elseif (!array_key_exists($field, $current) || !$this->sameMetadataValue($old, $value)) {
                $changes[$field] = $value;
            }
        }
        return $changes;
    }

    private function sameMetadataValue(string $old, string $value): bool
    {
        if (!str_contains($old, ',') && !str_contains($value, ',')) {
            return strtolower($old) == strtolower($value);
        }

        // Keep the sync's order-independent comparison of comma-separated values.
        $existing = array_unique(explode(',', $old));
        $incoming = array_unique(explode(',', $value));
        if (count($existing) !== count($incoming)) {
            return false;
        }
        $existing = array_map(static fn ($part) => strtolower(trim($part)), $existing);
        foreach ($incoming as $part) {
            if (!in_array(strtolower(trim($part)), $existing)) {
                return false;
            }
        }
        return true;
    }

    public function shouldProcessFieldUpdates(): bool
    {
        return !$this->readOnly || $this->dryRun !== null;
    }

    public function updateField($id, $key, $value, array $current = []): string|false
    {
        if ($this->dryRun !== null) {
            $this->dryRun->record($id, $key, (string) $value, $current);
            return 'true';
        }
        return $this->doApiCall('update_field', ['param1' => $id, 'param2' => $key, 'param3' => (string) $value]);
    }

    public function createResource($file): string|false
    {
        return $this->doApiCall('create_resource', [
            'param1' => 1, 'param2' => 0, 'param3' => $file, 'param4' => 0, 'param5' => '', 'param6' => '', 'param7' => '',
        ], 7200);
    }

    private function doApiCall(string $function, array $parameters, ?int $timeout = null): string|false
    {
        if (!in_array($function, self::READ_FUNCTIONS, true)) {
            $this->requireWriteAccess();
        }
        // Preserve the configured username verbatim, including existing URL encoding.
        $query = 'user=' . $this->apiUsername . '&' . http_build_query(['function' => $function] + $parameters, '', '&');
        $url = $this->apiUrl . '?' . $query . '&sign=' . $this->getSign($query);
        if($timeout === null) {
            $data = file_get_contents($url);
        } else {
            $ctx = stream_context_create(array('http'=> [ 'timeout' => $timeout ]));
            $data = file_get_contents($url, false, $ctx);
        }
        return $data;
    }

    private function getSign($query): string
    {
        return hash('sha256', $this->apiKey . $query);
    }
}
