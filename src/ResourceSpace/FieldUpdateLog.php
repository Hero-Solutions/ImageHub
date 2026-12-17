<?php

namespace App\ResourceSpace;

use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class FieldUpdateLog
{
    private readonly string $file;
    private $stream;
    private int $updates = 0;

    public function __construct(string $projectDir, private readonly string $source, OutputInterface $output)
    {
        $this->file = sprintf('%s/var/resourcespace-%s-%s-%s.jsonl', $projectDir, $source, date('Ymd-His'), bin2hex(random_bytes(4)));
        $this->stream = fopen($this->file . '.part', 'xb');
        if (!$this->stream || !chmod($this->file . '.part', 0600)) {
            throw new RuntimeException('Could not create a private ResourceSpace log in var/.');
        }
        $output->writeln('Dry run: ResourceSpace writes are logged. ImageHub tables and exports are updated normally.');
    }

    public function record(int $ref, string $field, string $value, array $current): void
    {
        $line = json_encode([
            'resource_id' => $ref,
            'sourceinvnr' => $current['sourceinvnr'] ?? null,
            'originalfilename' => $current['originalfilename'] ?? null,
            'source' => $this->source,
            'field' => $field,
            'old_value' => $current[$field] ?? null,
            'new_value' => $value,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        if (fwrite($this->stream, $line) !== strlen($line)) {
            throw new RuntimeException('Could not write the ResourceSpace log.');
        }
        ++$this->updates;
    }

    public function finish(OutputInterface $output): void
    {
        if (!fclose($this->stream) || !rename($this->file . '.part', $this->file)) {
            throw new RuntimeException('Could not finish the ResourceSpace log.');
        }
        $output->writeln("Logged $this->updates ResourceSpace field updates.");
        $output->writeln($this->file, OutputInterface::OUTPUT_RAW);
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
            unlink($this->file . '.part');
        }
    }
}
