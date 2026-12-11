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
            [
                'token' => 'secret',
                'sender' => ['siteId' => 1, 'uri' => 'blog/post'],
                'changes' => 1,
                'everything' => false,
                'elements' => [['type' => null, 'group' => null, 'siteId' => 1, 'uri' => 'blog/post']],
            ],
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

    public function testElementsListTypeGroupAndAllSites(): void
    {
        // Saving a news entry in site 1: the other sites are listed, but the
        // saved page stays the sender and only counts once
        $set = new ChangeSet();
        $set->add(1, 'news/post', 'entry', 'news');
        $set->addLocalized(2, 'fr/actualites/article', 'entry', 'news');
        $set->addLocalized(3, 'it/novita/articolo', 'entry', 'news');

        $this->assertSame(1, $set->count());
        $this->assertSame(['siteId' => 1, 'uri' => 'news/post'], $set->sender());
        $this->assertSame('site 1: news/post (news)', $set->summary());

        $payload = $set->payload('t');
        $this->assertFalse($payload['everything']);
        $this->assertSame([
            ['type' => 'entry', 'group' => 'news', 'siteId' => 1, 'uri' => 'news/post'],
            ['type' => 'entry', 'group' => 'news', 'siteId' => 2, 'uri' => 'fr/actualites/article'],
            ['type' => 'entry', 'group' => 'news', 'siteId' => 3, 'uri' => 'it/novita/articolo'],
        ], $payload['elements']);
    }

    public function testLocalizedVersionAlsoSavedIsListedOnce(): void
    {
        $set = new ChangeSet();
        $set->add(1, 'about', 'entry', 'pages');
        $set->addLocalized(1, 'about', 'entry', 'pages');

        $this->assertCount(1, $set->elements());
    }

    public function testElementsWithoutUriAreToldApartByTypeAndGroup(): void
    {
        $set = new ChangeSet();
        $set->add(1, null, 'asset', 'images');
        $set->add(1, null, 'globalset', 'footer');
        $set->add(1, null, 'asset', 'images');

        $this->assertSame(2, $set->count());
        $this->assertSame('2 changes (asset:images, globalset:footer)', $set->summary());
        $this->assertSame([
            ['type' => 'asset', 'group' => 'images', 'siteId' => 1, 'uri' => null],
            ['type' => 'globalset', 'group' => 'footer', 'siteId' => 1, 'uri' => null],
        ], $set->elements());
    }

    public function testEverythingHasNoElements(): void
    {
        $set = new ChangeSet();
        $set->add(1, 'about', 'entry', 'pages');
        $set->addEverything();

        $payload = $set->payload('t');
        $this->assertTrue($payload['everything']);
        $this->assertSame([], $payload['elements']);
    }

    public function testClearAlsoForgetsLocalizedVersions(): void
    {
        $set = new ChangeSet();
        $set->add(1, 'about', 'entry', 'pages');
        $set->addLocalized(2, 'fr/a-propos', 'entry', 'pages');
        $set->clear();

        $this->assertTrue($set->isEmpty());
        $this->assertSame([], $set->elements());
    }

    public function testClear(): void
    {
        $set = new ChangeSet();
        $set->add(1, 'about');
        $set->clear();

        $this->assertTrue($set->isEmpty());
    }
}
