<?php

declare(strict_types=1);

namespace FakeEveryPay;

/**
 * The fake: it routes each request to the API (/api), the test control API (/_fake) or the pages, and runs the
 * worker's round (tick) for bin/worker.
 */
final class App
{
    public const VERSION = '0.1.0';

    private readonly Store $store;
    private readonly Callbacks $callbacks;
    private readonly Gateway $gateway;

    /**
     * @param Config $config
     * @param \PDO $db from Store::connect()
     * @param Clock $clock
     * @param Sender $sender
     */
    public function __construct(private readonly Config $config, \PDO $db, private readonly Clock $clock, Sender $sender)
    {
        $this->store = new Store($db);
        $this->callbacks = new Callbacks($this->store, $sender, $clock, $config);
        $this->gateway = new Gateway($this->store, $this->callbacks, $clock, $config, Methods::load($config));
    }

    /**
     * The fake as the environment configures it.
     *
     * @return self
     */
    public static function fromEnvironment(): self
    {
        $config = Config::fromEnvironment();

        return new self($config, Store::connect($config->database), new SystemClock(), new CurlSender());
    }

    /**
     * Answers a request. A failure the fake did not expect answers 500, in EveryPay's shape on the API.
     *
     * @param Request $request
     * @return Response
     */
    public function handle(Request $request): Response
    {
        $path = $request->path;
        try {
            if ($path === '/api' || str_starts_with($path, '/api/')) {
                return (new Api($this->gateway, $this->store, $this->config, $this->clock))->handle($request, substr($path, 4));
            }
            if ($path === '/_fake' || str_starts_with($path, '/_fake/')) {
                return (new Control($this->gateway, $this->store, $this->callbacks, $this->config))->handle($request, substr($path, 6));
            }

            return (new Pages($this->gateway, $this->store, $this->callbacks, $this->config))->handle($request);
        } catch (ApiError $error) {
            return $error->response();
        } catch (\Throwable $error) {
            error_log('fake-everypay: ' . $error);
            if (str_starts_with($path, '/_fake')) {
                return Response::json(['error' => $error->getMessage()], 500);
            }

            return str_starts_with($path, '/api')
                ? Response::json(['error' => ['code' => 4999, 'message' => 'Failed to process a transaction because of technical errors']], 500)
                : Response::html('<!doctype html><title>Error | fake-everypay</title><h1>Something went wrong</h1><p>See the server log.</p>', 500);
        }
    }

    /**
     * One round of the worker: the bank answers that are due, then the callbacks that are due.
     *
     * @return array{advanced: int, delivered: int}
     */
    public function tick(): array
    {
        return ['advanced' => $this->gateway->advance(), 'delivered' => $this->callbacks->deliverDue()];
    }
}
