<?php

namespace Tests\Feature;

use App\Console\Commands\WorkMediaQueue;
use App\Models\MediaWorker;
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
        $this->assertSame(['media-inspect', 'media'], $this->queuesFor(null));
        $this->assertSame(['media'], $this->queuesFor('media'));
        $this->assertSame(['media'], $this->queuesFor(' media , unknown '));
        $this->assertSame(['media-inspect', 'media'], $this->queuesFor('unknown'));

        config(['operations.worker_queues' => ['media']]);
        $command = new WorkMediaQueue;
        $method = new \ReflectionMethod($command, 'makeWorkerProcess');
        $command->setLaravel($this->app);
        $command->setInput(new \Symfony\Component\Console\Input\ArrayInput([], $command->getDefinition()));
        $process = $method->invoke($command, new MediaWorker(['id' => 'worker-test']));
        $this->assertContains('--queue=media', array_map(fn (string $part): string => trim($part, "'\""), explode(' ', $process->getCommandLine())));
        $this->assertStringNotContainsString('media-inspect', $process->getCommandLine());

        // A light worker (uploads and mail) takes only media-inspect, whatever the server setting.
        $command = new WorkMediaQueue;
        $command->setLaravel($this->app);
        $command->setInput(new \Symfony\Component\Console\Input\ArrayInput(['--queues' => 'media-inspect, nonsense'], $command->getDefinition()));
        $line = $method->invoke($command, new MediaWorker(['id' => 'worker-light']))->getCommandLine();
        $this->assertStringContainsString('--queue=media-inspect', str_replace(["'", '"'], '', $line));
        $this->assertStringNotContainsString('nonsense', $line);
    }
}
