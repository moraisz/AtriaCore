<?php

declare(strict_types=1);

namespace Tests\Fixtures\architecture\Nested;

final class FinalService {}

abstract class BaseService {}

interface ServiceContract {}

trait ServiceBehavior {}

enum ServiceState
{
    case Ready;
}
