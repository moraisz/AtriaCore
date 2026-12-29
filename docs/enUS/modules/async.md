# Async

`Atria\Async` overlaps independent I/O inside one request. It does not run PHP code in
parallel: the tasks share one PHP thread and take turns while they wait. How requests are
spread over threads is in
[Threads and Concurrency](../02-runtime-lifecycle.md#threads-and-concurrency).

Applications use `Task` and the `Future` it returns. `EventLoop` and `Suspension` are
`@internal`: only the HTTP client and the database drivers use them.

## Running Tasks Together

`Task::concurrently()` starts every closure as a task, waits for all of them and returns their
results. The results keep the keys of the arguments, so named arguments give named results:

```php
use Atria\Async\Task;

$page = Task::concurrently(
    weather: fn() => $http->get('https://api.example.com/weather')->json(),
    orders: fn() => Order::forUser($id),
);

// $page['weather'], $page['orders']
```

A task can call `Task::concurrently()` too: only that task waits for the inner ones.

## Running One Task

`Task::run()` returns a `Future` at once. `await()` waits for the task and returns its value,
and can be called again; `isComplete()` tells whether the task has finished, without waiting:

```php
$weather = Task::run(fn() => $http->get('https://api.example.com/weather')->json());

$orders = Order::forUser($id);

$forecast = $weather->await();
```

The task does not start inside `Task::run()`. It starts, and advances, only while something
runs the event loop: an `await()`, a `Task::concurrently()`, or a PostgreSQL query that waits
for the server. In the example, the HTTP request overlaps the query only on PostgreSQL. To
overlap work on every driver, put both sides in `Task::concurrently()`.

Always await the task. It is not a background job: what has not finished when the request ends
is dropped, and a task that nothing waited for may never have started.

## When a Task Fails

A task that throws does not affect the others, and nothing cancels a task halfway.

- `Task::concurrently()` waits until every task has finished, and only then throws. With more
  than one failure, it throws the first in the order of the arguments, not in time. The other
  exceptions and all the results are lost.
- `await()` throws the exception of its task, every time it is called.
- The exception of a task that is never awaited is lost: it is not thrown or logged.

What the other tasks did, such as writing to the database, stays done. To keep the results of
the tasks that worked, handle the failure inside the task:

```php
use Atria\Http\Client\Exceptions\HttpClientException;

[$weather, $orders] = Task::concurrently(
    function () use ($http): mixed {
        try {
            return $http->get('https://api.example.com/weather')->json();
        } catch (HttpClientException) {
            return null;
        }
    },
    fn() => Order::forUser($id),
);
```

## What Overlaps

A task gives its turn to the others only when it waits in one of these:

| Operation | Inside a task |
| --- | --- |
| [HTTP client](http.md#http-client) | Suspends the task until the response arrives. |
| PostgreSQL | Suspends the task while connecting and querying. |
| MySQL and MariaDB | Suspends the task while querying; connecting blocks the thread. |
| SQLite | Blocks the thread. |
| Anything else, such as `sleep()`, files, `curl_exec()` or a long calculation | Blocks the thread, and every task with it. |

Tasks on the same database also share its pool of connections and have rules for transactions:
see [Concurrent queries](database.md#concurrent-queries).

Tasks share memory and the container, so they receive the same instance of a `singleton()` or
`scoped()` service. Do not let two tasks change the state of the same object: the order in
which they do it depends on which answer arrives first.

## The Event Loop

`EventLoop` runs each task in a Fiber. There is one loop per PHP thread, and each iteration
(`tick()`):

1. Runs the callbacks deferred to this iteration, which start new tasks and resume those whose
   wait has ended.
2. Waits for the watched streams with `stream_select()`, at most until the next timer, and runs
   the callbacks of the ready ones.
3. Runs the timers that are due.

Code that has to wait asks the loop for a `Suspension` and calls `suspend()`:

- In a Fiber created by the loop, it suspends that Fiber. `resume()` or `throw()` on the
  `Suspension` schedules it to continue in the next iteration.
- Anywhere else, including a Fiber created by other code, it runs the loop until the value
  arrives. The caller blocks as in synchronous code.

Two mistakes raise a `LogicException` instead of blocking forever: blocking inside a callback of
the loop, and waiting outside a task for something that no callback, timer or stream can resume.

A driver without a stream to watch polls with a short timer: the HTTP client and MySQL check
their pending operations every millisecond while a task waits for them.

After every request, including failed ones, `reset()` drops the callbacks, timers and watchers
that are left. The tasks still suspended are destroyed, which runs their `finally` blocks.
