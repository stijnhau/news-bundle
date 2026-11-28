<?php

declare(strict_types=1);

namespace Stijnhau\NewsBundle\Event;

use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Stijnhau\NewsBundle\Model\AbstractNewsPost;

/**
 * A post was published, updated or (just before it goes) deleted - one of
 * the NewsAdmin::* constants. Dispatched before the flush, so a listener's
 * own writes (a push notification row, a cache tag) land with it.
 */
final class NewsChangedEvent
{
    public function __construct(
        public readonly string $action,
        public readonly AbstractNewsPost $post,
        public readonly ModeratableUserInterface $admin,
    ) {
    }
}
