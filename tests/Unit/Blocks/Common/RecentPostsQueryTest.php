<?php

namespace TekstTV\Tests\Unit\Blocks\Common;

use Brain\Monkey\Functions;
use TekstTV\Blocks\Common\RecentPostsQuery;
use TekstTV\Tests\Unit\TestCase;

class RecentPostsQueryTest extends TestCase
{
    public function test_args_ignore_sticky_posts(): void
    {
        Functions\when('get_option')->justReturn(0);

        $this->assertTrue(RecentPostsQuery::args(1, [])['ignore_sticky_posts'] ?? false);
    }
}
