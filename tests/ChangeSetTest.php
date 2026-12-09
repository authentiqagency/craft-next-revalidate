<?php

namespace authentiqagency\nextrevalidate\tests;

use authentiqagency\nextrevalidate\ChangeSet;
use PHPUnit\Framework\TestCase;

final class ChangeSetTest extends TestCase
{
    public function testStartsEmpty(): void
    {
        $set = new ChangeSet();

        $this->assertTrue($set->isEmpty());
        $this->assertSame(0, $set->count());
    }

    public function testSinglePageNamesTheSender(): void
    {
        $set = new ChangeSet();
        $set->add(1, 'blog/post');

        $this->assertSame(['siteId' => 1, 'uri' => 'blog/post'], $set->sender());
        $this->assertSame('site 1: blog/post', $set->summary());
        $this->assertSame(
            ['token' => 'secret', 'sender' => ['siteId' => 1, 'uri' => 'blog/post'], 'changes' => 1],
            $set->payload('secret'),
        );
    }

    public function testSameElementTwiceIsOneChange(): void
    {
        // e.g. afterSave and afterMoveInStructure in the same request
        $set = new ChangeSet();
        $set->add(1, 'about');
        $set->add(1, 'about');

        $this->assertSame(1, $set->count());
        $this->assertSame(['siteId' => 1, 'uri' => 'about'], $set->sender());
    }

    public function testSeveralChangesRefreshEverything(): void
    {
        $set = new ChangeSet();
        $set->add(1, 'about');
        $set->add(2, 'ueber-uns');

        $this->assertSame([], $set->sender());
        $this->assertSame('2 changes', $set->summary());
        $this->assertSame(2, $set->payload('t')['changes']);
    }

    public function testChangeWithoutUriRefreshesEverything(): void
    {
        // Navigation nodes, assets, globals have no URI
        $set = new ChangeSet();
        $set->add(1, null);

        $this->assertSame([], $set->sender());
        $this->assertSame('1 change without URL', $set->summary());
    }

    public function testPageWithNavigationNodesStillNamesThePage(): void
    {
        // Saving a page also saves its linked navigation nodes (one per site)
        $set = new ChangeSet();
        $set->add(1, null);
        $set->add(3, null);
        $set->add(1, 'products/shop');

        $this->assertSame(['siteId' => 1, 'uri' => 'products/shop'], $set->sender());
        $this->assertSame('site 1: products/shop (+2 without URL)', $set->summary());
        $this->assertSame(3, $set->payload('t')['changes']);
    }

    public function testEmptyUriCountsAsNoUri(): void
    {
        $set = new ChangeSet();
        $set->add(1, '');

        $this->assertSame([], $set->sender());
    }

    public function testHomepageUriIsKept(): void
    {
        // Craft's homepage URI is "__home__"
        $set = new ChangeSet();
        $set->add(1, '__home__');

        $this->assertSame(['siteId' => 1, 'uri' => '__home__'], $set->sender());
    }

    public function testEverythingWins(): void
    {
        $set = new ChangeSet();
        $set->addEverything();

        $this->assertSame([], $set->sender());
        $this->assertSame('everything', $set->summary());

        $set->add(1, 'about');
        $this->assertSame([], $set->sender());
        $this->assertSame('everything', $set->summary());
    }

    public function testClear(): void
    {
        $set = new ChangeSet();
        $set->add(1, 'about');
        $set->clear();

        $this->assertTrue($set->isEmpty());
    }
}
