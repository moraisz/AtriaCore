<?php

declare(strict_types=1);

namespace Atria\Modules\View\Exceptions;

/** There is no file for the name of a view, layout or included component. */
final class ViewNotFoundException extends \InvalidArgumentException {}
