<?php

declare(strict_types=1);

namespace Automations;

use Amp\ByteStream\ReadableIterableStream;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Pipeline\Queue;
use Automations\Support\Camera;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Stewart\Contracts\App;
use Stewart\Contracts\Automation;
use Stewart\Contracts\Disposable;
use Stewart\Contracts\Event\HaEvent;
use Stewart\Contracts\HaContext;
use Stewart\Contracts\Schedule\Scheduler;
use Stewart\Contracts\State\EntityState;
use Stewart\Contracts\State\StateChange;
use Stewart\Contracts\Time\Duration;

/**
 * A live web dashboard served from the Stewart worker itself (amphp/http-server on PAM): every device, the alerts and
 * the camera, pushed to the browser with Server-Sent Events as Home Assistant reports changes. Read-only.
 *
 * It answers only requests addressed to a loopback name (127.0.0.1, localhost, [::1]) or to one of $allowedHosts.
 * Anything else gets 421: a web page that rebinds its own name to 127.0.0.1 (DNS rebinding) would otherwise read the
 * camera and the house's state as same-origin.
 */
#[Automation(id: 'dashboard')]
final class Dashboard implements App, Disposable
{
    private const array DOMAINS = ['light', 'switch', 'lock', 'cover', 'valve', 'climate', 'alarm_control_panel', 'binary_sensor', 'sensor', 'fan'];

    private const int MAX_CLIENTS = 16;

    private const array LOOPBACK_HOSTS = ['127.0.0.1', 'localhost', '[::1]'];

    private ?SocketHttpServer $server = null;

    /** @var array<int, Queue<string>> */
    private array $clients = [];

    /** @var array<int, int> frames queued but not yet read, per client */
    private array $pending = [];

    private int $nextClient = 0;

    /** @var array<string, true> lowercase "host" (any port) or "host:port" */
    private readonly array $hosts;

    /**
     * @param list<string> $allowedHosts other names the dashboard is opened by, such as a reverse proxy's
     *                                   ("home.example.com") or a LAN name with its port ("pam-home.lan:8099")
     */
    public function __construct(
        private readonly HaContext $ha,
        private readonly Scheduler $scheduler,
        private readonly LoggerInterface $logger,
        private readonly Camera $camera,
        private readonly string $listen = '127.0.0.1:8099',
        private readonly string $cameraEntity = 'image.front_door_camera',
        array $allowedHosts = [],
    ) {
        $hosts = [];
        foreach ([...self::LOOPBACK_HOSTS, ...$allowedHosts] as $host) {
            $host = strtolower(trim($host));
            if ($host !== '') {
                $hosts[$host] = true;
            }
        }
        $this->hosts = $hosts;
    }

    public function initialize(): void
    {
        $this->ha->watchStateChanges('*')->subscribe(function (StateChange $change): void {
            if ($change->to !== null && $this->shows($change->to)) {
                $this->broadcast('state', $this->describe($change->to));
            }
        });
        $this->ha->watchEvents('pam_home_alert')->subscribe(function (HaEvent $event): void {
            $this->broadcast('alert', ['text' => $event->data['text'] ?? '', 'at' => date('H:i:s')]);
        });
        // A comment every 20 s keeps proxies from closing the stream and finds clients that left.
        $this->scheduler->runEvery(Duration::seconds(20), fn () => $this->send(": ping\n\n"));

        $this->server = SocketHttpServer::createForDirectAccess(new NullLogger());
        $this->server->expose($this->listen);
        $this->server->start(new ClosureRequestHandler($this->handle(...)), new DefaultErrorHandler());
        $this->logger->info('Dashboard listening', ['url' => "http://{$this->listen}/"]);
    }

    public function dispose(): void
    {
        foreach ($this->clients as $queue) {
            $queue->complete();
        }
        $this->clients = $this->pending = [];
        $this->server?->stop();
        $this->server = null;
    }

    private function handle(Request $request): Response
    {
        if (!$this->allowsHost($request->getUri()->getHost(), $request->getUri()->getPort())) {
            return new Response(421, ['content-type' => 'text/plain'], 'Misdirected request: open the dashboard at http://127.0.0.1 or add this host to allowedHosts');
        }

        return match ($request->getUri()->getPath()) {
            '/' => new Response(200, ['content-type' => 'text/html; charset=utf-8', 'cache-control' => 'no-cache'], (string) file_get_contents(\dirname(__DIR__) . '/resources/dashboard.html')),
            '/api/states' => $this->json($this->snapshot()),
            '/events' => $this->events(),
            '/camera' => $this->cameraStill(),
            default => new Response(404, ['content-type' => 'text/plain'], 'Not found'),
        };
    }

    /** The HTTP server takes the host and port from the Host header (or :authority) and refuses requests without one. */
    private function allowsHost(string $host, ?int $port): bool
    {
        $host = strtolower($host);

        return isset($this->hosts[$host]) || ($port !== null && isset($this->hosts["{$host}:{$port}"]));
    }

    private function events(): Response
    {
        if (\count($this->clients) >= self::MAX_CLIENTS) {
            return new Response(503, ['content-type' => 'text/plain', 'retry-after' => '10'], 'Too many dashboards open');
        }
        /** @var Queue<string> $queue */
        $queue = new Queue(64);
        $id = $this->nextClient++;
        $this->clients[$id] = $queue;
        $queue->pushAsync("retry: 3000\n\n")->ignore();

        return new Response(200, [
            'content-type' => 'text/event-stream',
            'cache-control' => 'no-cache',
            'x-accel-buffering' => 'no',
        ], new ReadableIterableStream($queue->pipe()));
    }

    private function cameraStill(): Response
    {
        $image = $this->camera->snapshot($this->cameraEntity);

        return $image === null
            ? new Response(503, ['content-type' => 'text/plain'], 'Camera unavailable')
            : new Response(200, ['content-type' => str_starts_with($image, "\x89PNG") ? 'image/png' : 'image/jpeg', 'cache-control' => 'no-store'], $image);
    }

    /** @param array<string, mixed> $data */
    private function broadcast(string $event, array $data): void
    {
        $this->send("event: {$event}\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n\n");
    }

    private function send(string $frame): void
    {
        foreach ($this->clients as $id => $queue) {
            if ($queue->isDisposed() || $queue->isComplete()) {
                unset($this->clients[$id], $this->pending[$id]); // the browser went away

                continue;
            }
            // A client more than 64 frames behind is dropped instead of growing memory.
            if (($this->pending[$id] ?? 0) >= 64) {
                unset($this->clients[$id], $this->pending[$id]);
                $queue->complete();

                continue;
            }
            $this->pending[$id] = ($this->pending[$id] ?? 0) + 1;
            $queue->pushAsync($frame)
                ->map(function () use ($id): void {
                    isset($this->pending[$id]) && --$this->pending[$id];
                })
                ->catch(function () use ($id): void {
                    unset($this->clients[$id], $this->pending[$id]);
                })
                ->ignore();
        }
    }

    /** @return list<array<string, mixed>> */
    public function snapshot(): array
    {
        $entities = [];
        foreach ($this->ha->listStates() as $state) {
            if ($this->shows($state)) {
                $entities[] = $this->describe($state);
            }
        }
        usort($entities, static fn (array $a, array $b): int => [$a['domain'], $a['name']] <=> [$b['domain'], $b['name']]);

        return $entities;
    }

    private function shows(EntityState $state): bool
    {
        $domain = $state->getDomain();
        if (!\in_array($domain, self::DOMAINS, true)) {
            return false;
        }
        // Only the sensors a person cares about, not batteries and sun times.
        return $domain !== 'sensor' || \in_array($state->entityId->value, ['sensor.outside_temperature', 'sensor.outside_humidity', 'sensor.power_consumption', 'sensor.carbon_dioxide'], true);
    }

    /** @return array<string, mixed> */
    private function describe(EntityState $state): array
    {
        $attributes = $state->attributes;

        return [
            'id' => $state->entityId->value,
            'domain' => $state->getDomain(),
            'name' => is_string($attributes['friendly_name'] ?? null) ? $attributes['friendly_name'] : $state->entityId->value,
            'state' => $state->state,
            'unit' => is_string($attributes['unit_of_measurement'] ?? null) ? $attributes['unit_of_measurement'] : null,
            'brightness' => is_numeric($attributes['brightness'] ?? null) ? (int) round((float) $attributes['brightness'] / 2.55) : null,
            'temperature' => is_numeric($attributes['current_temperature'] ?? null) ? (float) $attributes['current_temperature'] : null,
            'target' => is_numeric($attributes['temperature'] ?? null) ? (float) $attributes['temperature'] : null,
            'deviceClass' => is_string($attributes['device_class'] ?? null) ? $attributes['device_class'] : null,
        ];
    }

    private function json(mixed $data): Response
    {
        return new Response(200, ['content-type' => 'application/json', 'cache-control' => 'no-cache'], json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
