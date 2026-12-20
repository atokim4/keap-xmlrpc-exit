<?php

declare(strict_types=1);

namespace KeapExit\Rest;

/**
 * A full page came back without next_page_token (or with a repeated token) and the
 * endpoint offers no safe way to resume. Raised instead of silently truncating.
 */
final class PaginationGapException extends \RuntimeException
{
}
