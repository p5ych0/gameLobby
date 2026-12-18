<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use RuntimeException;

final class RaceChild
{
    private mixed $process;
    private array $pipes;

    public function __construct(array $task)
    {
        $pipes = [];
        $this->process = proc_open([PHP_BINARY, __DIR__.'/race-child.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        if (!is_resource($this->process)) {
            throw new RuntimeException('Cannot start a real independent PHP test process.');
        }
        $this->pipes = $pipes;
        stream_set_timeout($this->pipes[1], 20);
        fwrite($this->pipes[0], json_encode($task, JSON_THROW_ON_ERROR).PHP_EOL);
        fflush($this->pipes[0]);
    }

    public function read(): array
    {
        $line = fgets($this->pipes[1]);
        if ($line === false) {
            throw new RuntimeException('The child process timed out or ended without a result.');
        }

        return json_decode(trim($line), true, 64, JSON_THROW_ON_ERROR);
    }

    public function release(): void
    {
        fwrite($this->pipes[0], "go\n");
        fflush($this->pipes[0]);
    }

    public function close(): void
    {
        if (is_resource($this->process)) {
            if (proc_get_status($this->process)['running']) {
                proc_terminate($this->process);
            }
            foreach ($this->pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($this->process);
        }
    }
}
