<?php

declare(strict_types=1);

namespace PlayLater\Tests\Unit\Action;

use PHPUnit\Framework\TestCase;
use PlayLater\Action\PageContext;

final class PageContextTest extends TestCase
{
    private PageContextHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new PageContextHarness();
    }

    public function testBuildPaginationOmitsNextUrlWhenThereIsNoNextPage(): void
    {
        $pagination = $this->harness->buildPaginationPublic(['date' => 'last-week'], 200, 100, false);

        self::assertSame(3, $pagination['page']);
        self::assertSame('?offset=100&date=last-week', $pagination['prev_url']);
        self::assertNull($pagination['next_url']);
    }

    public function testBuildPaginationKeepsNextUrlWhenMoreResultsExist(): void
    {
        $pagination = $this->harness->buildPaginationPublic(['date' => 'last-week'], 200, 100, true);

        self::assertSame('?offset=300&date=last-week', $pagination['next_url']);
    }

    public function testPageSliceUsesTheExtraRecordToDetectAnotherPage(): void
    {
        $slice = $this->harness->pageSlicePublic(['a', 'b', 'c'], 2);

        self::assertTrue($slice['has_next']);
        self::assertSame(['a', 'b'], $slice['items']);
    }

    public function testReleaseWeeksBuildsArchiveLinksFromPopulatedFridays(): void
    {
        $weeks = $this->harness->releaseWeeksPublic([
            new \DateTimeImmutable('2026-08-28', new \DateTimeZone('America/New_York')),
            new \DateTimeImmutable('2016-06-17', new \DateTimeZone('America/New_York')),
        ]);

        self::assertSame(
            [
                ['url' => '/date/28/08/2026/', 'label' => 'August 28, 2026'],
                ['url' => '/date/17/06/2016/', 'label' => 'June 17, 2016'],
            ],
            $weeks,
        );
    }
}

final class PageContextHarness
{
    use PageContext;

    /**
     * @param array<string, mixed> $queryParams
     *
     * @return array{page: int, prev_url: ?string, next_url: ?string, limit: int}
     */
    public function buildPaginationPublic(array $queryParams, int $offset, int $limit, bool $hasNext): array
    {
        return $this->buildPagination($queryParams, $offset, $limit, $hasNext);
    }

    /**
     * @param list<string> $items
     *
     * @return array{items: list<string>, has_next: bool}
     */
    public function pageSlicePublic(array $items, int $limit): array
    {
        return $this->pageSlice($items, $limit);
    }

    /**
     * @param list<\DateTimeImmutable> $weeks
     *
     * @return list<array{url: string, label: string}>
     */
    public function releaseWeeksPublic(array $weeks): array
    {
        return $this->releaseWeeks($weeks);
    }
}
