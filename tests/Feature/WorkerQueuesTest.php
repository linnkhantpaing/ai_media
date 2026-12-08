<?php

namespace Tests\Feature;

use App\Console\Commands\WorkMediaQueue;
use App\Models\MediaWorker;
use Symfony\Component\Console\Input\ArrayInput;
use Tests\TestCase;

class WorkerQueuesTest extends TestCase
{
    private function queuesFor(?string $value): array
    {
        $value === null ? putenv('MEDIA_WORKER_QUEUES') : putenv('MEDIA_WORKER_QUEUES='.$value);
        try {
            return (require config_path('operations.php'))['worker_queues'];
        } finally {
            putenv('MEDIA_WORKER_QUEUES');
        }
    }

    public function test_each_server_chooses_the_queues_its_workers_take(): void
    {
        // The web server (default) takes uploads and videos; an extra worker server only makes videos.
        $all = ['media-inspect', 'media', 'media-ai', 'media-cpu-short', 'media-cpu-long'];
        $this->assertSame($all, $this->queuesFor(null));
        $this->assertSame(['media'], $this->queuesFor('media'));
        $this->assertSame(['media'], $this->queuesFor(' media , unknown '));
        $this->assertSame($all, $this->queuesFor('unknown'));
        $this->assertSame(['media-cpu-short', 'media-cpu-long'], $this->queuesFor('media-cpu-short,media-cpu-long'));

        config(['operations.worker_queues' => ['media']]);
        $command = new WorkMediaQueue;
        $method = new \ReflectionMethod($command, 'makeWorkerProcess');
        $command->setLaravel($this->app);
        $command->setInput(new ArrayInput([], $command->getDefinition()));
        $process = $method->invoke($command, new MediaWorker(['id' => 'worker-test']));
        $this->assertContains('--queue=media', array_map(fn (string $part): string => trim($part, "'\""), explode(' ', $process->getCommandLine())));
        $this->assertStringNotContainsString('media-inspect', $process->getCommandLine());

        // A light worker (uploads and mail) takes only media-inspect, whatever the server setting.
        $command = new WorkMediaQueue;
        $command->setLaravel($this->app);
        $command->setInput(new ArrayInput(['--queues' => 'media-inspect, nonsense'], $command->getDefinition()));
        $line = $method->invoke($command, new MediaWorker(['id' => 'worker-light']))->getCommandLine();
        $this->assertStringContainsString('--queue=media-inspect', str_replace(["'", '"'], '', $line));
        $this->assertStringNotContainsString('nonsense', $line);
    }
}
