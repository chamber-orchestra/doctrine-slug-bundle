<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational\EventSubscriber;

use ChamberOrchestra\DoctrineSlugBundle\EventSubscriber\SlugSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Integrational\Fixtures\Entity\Post;
use Tests\Integrational\Fixtures\Entity\PostAssignedId;
use Tests\Integrational\Fixtures\Entity\PostComposite;
use Tests\Integrational\Fixtures\Entity\PostShortSlug;
use Tests\Integrational\Fixtures\Entity\PostTinySlug;
use Tests\Integrational\Fixtures\Entity\PostUpdateSlug;
use Tests\Integrational\QueryLog;

final class SlugSubscriberWorkflowTest extends KernelTestCase
{
    private ?EntityManagerInterface $em = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine')->getManager();

        $tool = new SchemaTool($this->em);
        $classes = [
            $this->em->getClassMetadata(Post::class),
            $this->em->getClassMetadata(PostAssignedId::class),
            $this->em->getClassMetadata(PostComposite::class),
            $this->em->getClassMetadata(PostShortSlug::class),
            $this->em->getClassMetadata(PostUpdateSlug::class),
            $this->em->getClassMetadata(PostTinySlug::class),
        ];
        $tool->dropSchema($classes);
        $tool->createSchema($classes);
    }

    protected function tearDown(): void
    {
        if ($this->em) {
            $this->em->clear();
        }

        $this->em = null;
        parent::tearDown();
    }

    public function testSlugIsGeneratedOnPersist(): void
    {
        $post = new Post();
        $post->setName('Hello World');

        $this->em->persist($post);
        $this->em->flush();

        self::assertSame('hello-world', $post->getSlug());
    }

    public function testSlugIsUniqueAcrossEntities(): void
    {
        $first = new Post();
        $first->setName('Hello World');

        $second = new Post();
        $second->setName('Hello World');

        $this->em->persist($first);
        $this->em->persist($second);
        $this->em->flush();

        self::assertSame('hello-world', $first->getSlug());
        self::assertSame('hello-world-1', $second->getSlug());
    }

    public function testSlugIsNotUpdatedWhenSourceChanges(): void
    {
        $post = new Post();
        $post->setName('Hello World');

        $this->em->persist($post);
        $this->em->flush();

        $post->setName('Updated Title');
        $this->em->flush();

        self::assertSame('hello-world', $post->getSlug());
    }

    public function testSlugUpdatesWhenUpdateTrue(): void
    {
        $post = new PostUpdateSlug();
        $post->setName('Hello World');

        $this->em->persist($post);
        $this->em->flush();

        $post->setName('Updated Title');
        $this->em->flush();

        self::assertSame('updated-title', $post->getSlug());
    }

    public function testUnchangedNormalizedSlugKeepsItsOwnValueOnUpdate(): void
    {
        $post = new PostUpdateSlug();
        $post->setName('Hello World');
        $this->em->persist($post);
        $this->em->flush();

        $post->setName('Hello World!');
        QueryLog::$statements = [];
        $this->em->flush();
        self::assertSame('hello-world', $post->getSlug());
        self::assertCount(1, \array_filter(QueryLog::$statements, static fn (array $q): bool => \str_starts_with($q['sql'], 'SELECT')));

        $id = $post->getId();
        $this->em->clear();
        self::assertSame('hello-world', $this->em->find(PostUpdateSlug::class, $id)->getSlug());
    }

    public function testUpdateKeepsItsSuffixButStillChecksOtherRowsAndNewSlugs(): void
    {
        $first = new PostUpdateSlug();
        $first->setName('Hello World');
        $second = new PostUpdateSlug();
        $second->setName('Other');
        $this->em->persist($first);
        $this->em->persist($second);
        $this->em->flush();

        $second->setName('Hello World');
        $this->em->flush();
        self::assertSame('hello-world-1', $second->getSlug());

        $second->setName('Hello World!');
        $third = new PostUpdateSlug();
        $third->setName('Hello World');
        $this->em->persist($third);
        $this->em->flush();
        self::assertSame('hello-world', $first->getSlug());
        self::assertSame('hello-world-1', $second->getSlug());
        self::assertSame('hello-world-2', $third->getSlug());
    }

    public function testCompositeIdentifierExcludesOnlyTheUpdatedRowAfterBatchInsert(): void
    {
        $first = new PostComposite('A', 1, 'Main');
        $second = new PostComposite('A', 2, 'Other');
        $third = new PostComposite('B', 2, 'Main');
        foreach ([$first, $second, $third] as $post) {
            $this->em->persist($post);
        }
        $this->em->flush();
        $second->name = 'Main';
        $this->em->flush();
        $first->name = 'Main!';
        $second->name = 'Main!';
        $this->em->flush();
        $this->em->clear();

        self::assertSame('main', $first->slug);
        self::assertSame('main-1', $third->slug);
        self::assertSame('main-2', $this->em->find(PostComposite::class, ['tenant' => 'A', 'sequence' => 2])->slug);
    }

    public function testSlugUniquenessTrimsToLength(): void
    {
        $first = new PostShortSlug();
        $first->setName('Hello World');

        $second = new PostShortSlug();
        $second->setName('Hello World');

        $this->em->persist($first);
        $this->em->persist($second);
        $this->em->flush();

        self::assertSame('hello-worl', $first->getSlug());
        self::assertSame('hello-wo-1', $second->getSlug());
    }

    public function testSlugFromUnicodeSource(): void
    {
        $post = new Post();
        $post->setName('Привет мир');

        $this->em->persist($post);
        $this->em->flush();

        $slug = $post->getSlug();
        self::assertNotEmpty($slug);
        self::assertMatchesRegularExpression('/^[a-z0-9\-]+$/', $slug);
    }

    public function testSlugFromEmptyStringSource(): void
    {
        $post = new Post();
        $post->setName('');

        $this->em->persist($post);
        $this->em->flush();

        self::assertSame('', $post->getSlug());
    }

    public function testManualSlugIsPreservedOnUpdate(): void
    {
        $post = new PostUpdateSlug();
        $post->setName('Hello World');

        $this->em->persist($post);
        $this->em->flush();

        self::assertSame('hello-world', $post->getSlug());

        // Manually override slug and change source at the same time
        $post->setName('New Title');
        $post->setSlug('custom-slug');
        $this->em->flush();

        self::assertSame('custom-slug', $post->getSlug());
    }

    public function testDistinctInsertsUseBoundedQueriesWithoutChangingSlugOrder(): void
    {
        $posts = [];
        for ($i = 0; $i < 257; ++$i) {
            $posts[] = $this->tiny('a'.$i);
        }
        QueryLog::$statements = [];
        $this->em->flush();

        self::assertCount(2, $this->selects());
        foreach ($this->selects() as $select) {
            self::assertLessThanOrEqual(256, \count($select['params']));
        }
        self::assertSame(
            \array_map(static fn (int $i): string => 'a'.$i, \range(0, 256)),
            \array_map(static fn (PostTinySlug $post): string => $post->getSlug(), $posts),
        );
    }

    public function testBatchSelectsAreScopedToClassAndReservationsFollowFlushOrder(): void
    {
        $this->tiny('x');
        $this->em->flush();

        $first = $this->tiny('x');
        $anotherClass = $this->short('x');
        $literalSuffix = $this->tiny('x-1');
        $last = $this->tiny('x');
        $number = $this->tiny('123');
        $this->em->flush();

        self::assertSame('x-1', $first->getSlug());
        self::assertSame('x', $anotherClass->getSlug());
        self::assertSame('x-1-1', $literalSuffix->getSlug());
        self::assertSame('x-2', $last->getSlug());
        self::assertSame('123', $number->getSlug());
    }

    public function testBulkRenamesShareThePreferredLookupWithoutStealingAnotherRowsSlug(): void
    {
        $posts = [];
        foreach (\range(0, 99) as $i) {
            $post = new PostUpdateSlug();
            $post->setName('Post '.$i);
            $this->em->persist($post);
            $posts[] = $post;
        }
        $this->em->flush();
        foreach ($posts as $i => $post) {
            $post->setName(0 === $i % 2 ? 'Post '.$i.'!' : 'Renamed '.$i);
        }

        QueryLog::$statements = [];
        $this->em->flush();
        self::assertCount(1, \array_filter(QueryLog::$statements, static fn (array $q): bool => \str_starts_with($q['sql'], 'SELECT')));
        foreach ($posts as $i => $post) {
            self::assertSame((0 === $i % 2 ? 'post-' : 'renamed-').$i, $post->getSlug());
        }

        $posts[0]->setName('Renamed 1');
        $posts[1]->setName('Renamed 1!');
        $posts[2]->setName('Renamed 1');
        $insert = new PostUpdateSlug();
        $insert->setName('Renamed 1');
        $this->em->persist($insert);
        $this->em->flush();
        self::assertSame('renamed-1-1', $posts[0]->getSlug());
        self::assertSame('renamed-1', $posts[1]->getSlug());
        self::assertSame('renamed-1-2', $posts[2]->getSlug());
        self::assertSame('renamed-1-3', $insert->getSlug());
    }

    public function testEarlierUpdateCannotConsumeTheSuffixOwnedByALaterUpdate(): void
    {
        $claimant = new PostUpdateSlug();
        $claimant->setName('Other');
        $base = new PostUpdateSlug();
        $base->setName('Post');
        $owner = new PostUpdateSlug();
        $owner->setName('Post');
        foreach ([$claimant, $base, $owner] as $post) {
            $this->em->persist($post);
        }
        $this->em->flush();

        $claimant->setName('Post');
        $owner->setName('Post!');
        $this->em->flush();
        $this->em->clear();

        self::assertSame('post-2', $this->em->find(PostUpdateSlug::class, $claimant->getId())->getSlug());
        self::assertSame('post-1', $this->em->find(PostUpdateSlug::class, $owner->getId())->getSlug());
    }

    public function testAssignedNumericStringIdentifierDoesNotJumpTheUpdateQueue(): void
    {
        $first = new PostAssignedId(1, 'First');
        $second = new PostAssignedId('2', 'Second');
        $this->em->persist($first);
        $this->em->persist($second);
        $this->em->flush();

        $first->name = 'Same';
        $second->name = 'Same';
        $this->em->flush();

        self::assertSame('same', $first->slug);
        self::assertSame('same-1', $second->slug);
    }

    public function testDenseCollisionsAreStillCheckedTogetherAfterTwoRounds(): void
    {
        foreach (\range(0, 99) as $i) {
            foreach (['', '-1', '-2', '-3', '-4'] as $suffix) {
                $this->tiny('x'.$i.$suffix);
            }
        }
        $this->em->flush();

        $posts = [];
        foreach (\range(0, 99) as $i) {
            $posts[] = $this->tiny('x'.$i);
        }
        QueryLog::$statements = [];
        $this->em->flush();
        self::assertCount(6, $this->selects());
        foreach ($posts as $i => $post) {
            self::assertSame('x'.$i.'-5', $post->getSlug());
        }
    }

    public function testOneLookupForOneHundredFreshSlugs(): void
    {
        for ($i = 0; $i < 100; ++$i) {
            $this->tiny((string) $i);
        }
        QueryLog::$statements = [];
        $this->em->flush();

        self::assertCount(1, $this->selects());
        self::assertCount(100, $this->selects()[0]['params']);
    }

    public function testOneHundredOccupiedBasesShareTheirFirstSuffixLookup(): void
    {
        for ($i = 0; $i < 100; ++$i) {
            $this->tiny('x'.$i);
        }
        $this->em->flush();

        $posts = [];
        for ($i = 0; $i < 100; ++$i) {
            $posts[] = $this->tiny('x'.$i);
        }
        QueryLog::$statements = [];
        $this->em->flush();

        self::assertCount(2, $this->selects());
        self::assertCount(100, $this->selects()[1]['params']);
        foreach ($posts as $i => $post) {
            self::assertSame('x'.$i.'-1', $post->getSlug());
        }
    }

    public function testExistingFirstSuffixUsesOneExtraRoundForAllNumericBases(): void
    {
        for ($i = 0; $i < 100; ++$i) {
            $this->tiny((string) $i);
            $this->tiny($i.'-1');
        }
        $this->em->flush();

        $posts = [];
        for ($i = 0; $i < 100; ++$i) {
            $posts[] = $this->tiny((string) $i);
        }
        QueryLog::$statements = [];
        $this->em->flush();

        self::assertCount(3, $this->selects());
        self::assertSame(
            \array_map(static fn (int $i): string => $i.'-2', \range(0, 99)),
            \array_map(static fn (PostTinySlug $post): string => $post->getSlug(), $posts),
        );
    }

    public function testSuffixGapsAndOverlappingTruncatedPrefixesKeepInsertionOrder(): void
    {
        foreach (['abcde', 'abcdf', 'abc-1', 'abc-3', 'abc-4'] as $name) {
            $this->tiny($name);
        }
        $this->em->flush();

        $posts = [];
        foreach (['abcde', 'abcdf', 'abcde', 'abc-2', 'abcdf'] as $name) {
            $posts[] = $this->tiny($name);
        }
        $this->em->flush();
        self::assertSame(
            ['abc-2', 'abc-5', 'abc-6', 'abc-7', 'abc-8'],
            \array_map(static fn (PostTinySlug $post): string => $post->getSlug(), $posts),
        );
    }

    public function testRepeatedInsertsShareSuffixLookupsAndResetAfterFlush(): void
    {
        $this->tiny('x');
        $this->em->flush();

        QueryLog::$statements = [];
        $posts = [];
        for ($i = 0; $i < 100; ++$i) {
            $posts[] = $this->tiny('x');
        }
        $this->em->flush();
        self::assertSame('x-1', $posts[0]->getSlug());
        self::assertSame('x-100', $posts[99]->getSlug());
        self::assertCount(2, $this->selects());

        $next = $this->tiny('x');
        $this->tiny('other');
        $this->em->flush();
        self::assertSame('x-101', $next->getSlug());
    }

    public function testMultipleBatchUniqueness(): void
    {
        $posts = [];
        for ($i = 0; $i < 5; ++$i) {
            $post = new Post();
            $post->setName('Same Title');
            $this->em->persist($post);
            $posts[] = $post;
        }

        $this->em->flush();

        $slugs = \array_map(static fn (Post $p) => $p->getSlug(), $posts);
        self::assertCount(5, \array_unique($slugs), 'All slugs in a batch must be unique.');
        self::assertSame('same-title', $slugs[0]);
    }

    private function short(string $name): PostShortSlug
    {
        $post = new PostShortSlug();
        $post->setName($name);
        $this->em->persist($post);

        return $post;
    }

    public function testTruncatedCandidatesAreUniqueInOneFlush(): void
    {
        $posts = [$this->short('Hello World'), $this->short('Hello World'), $this->short('Hello World')];
        $this->em->flush();

        self::assertSame(['hello-worl', 'hello-wo-1', 'hello-wo-2'], \array_map(static fn ($p) => $p->getSlug(), $posts));
    }

    public function testTruncatedCandidatesAreUniqueAcrossFlushes(): void
    {
        $slugs = [];
        for ($i = 0; $i < 3; ++$i) {
            $slugs[] = $this->short('Hello World')->getSlug();
            $this->em->flush();
        }
        $slugs = \array_map(static fn ($p) => $p, $slugs);

        $all = \array_column($this->em->getRepository(PostShortSlug::class)->createQueryBuilder('p')->select('p.slug')->getQuery()->getArrayResult(), 'slug');
        \sort($all);
        self::assertSame(['hello-wo-1', 'hello-wo-2', 'hello-worl'], $all);
    }

    public function testExistingTruncatedSuffixedSlugIsNotReused(): void
    {
        $this->em->getConnection()->executeStatement('INSERT INTO '.$this->table()." (name, slug) VALUES ('x', 'abcdefghij'), ('y', 'abcdefgh-1')");
        $post = $this->short('abcdefghijkl');
        $this->em->flush();

        self::assertSame('abcdefgh-2', $post->getSlug());
    }

    public function testSuffixGrowthPastNineStaysWithinLength(): void
    {
        $posts = [];
        for ($i = 0; $i < 13; ++$i) {
            $posts[] = $this->short('Hello World');
        }
        $this->em->flush();

        $slugs = \array_map(static fn ($p) => $p->getSlug(), $posts);
        self::assertCount(13, \array_unique($slugs));
        foreach ($slugs as $slug) {
            self::assertLessThanOrEqual(10, \mb_strlen($slug));
        }
        self::assertContains('hello-w-10', $slugs);
    }

    public function testStaleStateFromFailedFlushIsDiscarded(): void
    {
        $found = null;
        foreach ($this->em->getEventManager()->getAllListeners() as $listeners) {
            foreach ($listeners as $l) {
                $found ??= $l instanceof SlugSubscriber ? $l : null;
            }
        }
        self::assertNotNull($found);
        // what a flush that failed before postFlush() leaves behind
        (new \ReflectionProperty($found, 'persisted'))->setValue($found, [PostShortSlug::class => ['slug' => ['hello-worl' => true]]]);

        $post = $this->short('Hello World');
        $this->em->flush();

        self::assertSame('hello-worl', $post->getSlug());
    }

    private function tiny(string $name): PostTinySlug
    {
        $post = new PostTinySlug();
        $post->setName($name);
        $this->em->persist($post);

        return $post;
    }

    /** @return list<array{sql: string, params: array<mixed>}> */
    private function selects(): array
    {
        return \array_values(\array_filter(QueryLog::$statements, static fn (array $q): bool => \str_starts_with($q['sql'], 'SELECT') && \str_contains($q['sql'], 'FROM PostTinySlug')));
    }

    public function testShortColumnDoesNotScanUnrelatedSlugs(): void
    {
        $table = $this->em->getClassMetadata(PostTinySlug::class)->getTableName();
        $this->em->getConnection()->executeStatement('INSERT INTO '.$table." (name, slug) VALUES ('x', 'a-1')");
        for ($i = 0; $i < 300; ++$i) {
            $this->em->getConnection()->executeStatement('INSERT INTO '.$table." (name, slug) VALUES ('x', 'z".\sprintf('%04d', $i)."')");
        }
        QueryLog::$statements = [];

        $post = $this->tiny('a');
        $this->em->flush();

        self::assertSame('a', $post->getSlug());
        $selects = $this->selects();
        self::assertCount(1, $selects);
        self::assertStringNotContainsStringIgnoringCase('like', $selects[0]['sql']);
        self::assertLessThanOrEqual(64, \count($selects[0]['params']), 'only a bounded set of candidates is looked up');
    }

    public function testShortColumnCollisionsAndSameFlushCandidates(): void
    {
        $this->em->getConnection()->executeStatement('INSERT INTO '.$this->em->getClassMetadata(PostTinySlug::class)->getTableName()." (name, slug) VALUES ('x', 'a'), ('x', 'a-1'), ('x', 'a-2')");
        $posts = [$this->tiny('a'), $this->tiny('a'), $this->tiny('a')];
        $this->em->flush();

        self::assertSame(['a-3', 'a-4', 'a-5'], \array_map(static fn ($p) => $p->getSlug(), $posts));
    }

    public function testShortColumnSuffixGrowthStaysWithinLength(): void
    {
        $posts = [];
        for ($i = 0; $i < 30; ++$i) {
            $posts[] = $this->tiny('abcdefgh');
        }
        $this->em->flush();

        $slugs = \array_map(static fn ($p) => $p->getSlug(), $posts);
        self::assertCount(30, \array_unique($slugs));
        foreach ($slugs as $slug) {
            self::assertLessThanOrEqual(5, \mb_strlen($slug));
        }
        self::assertContains('abc-9', $slugs);
        self::assertContains('ab-10', $slugs);
    }

    public function testManyCollisionsUseFewBoundedQueries(): void
    {
        $table = $this->em->getClassMetadata(PostTinySlug::class)->getTableName();
        $this->em->getConnection()->executeStatement('INSERT INTO '.$table." (name, slug) VALUES ('x', 'a')");
        for ($i = 1; $i <= 40; ++$i) {
            $this->em->getConnection()->executeStatement('INSERT INTO '.$table." (name, slug) VALUES ('x', 'a-".$i."')");
        }
        QueryLog::$statements = [];
        // a-10..a-40 exceed the length of 5 only at a-1000; here 'a-41' is the first free slug
        $post = $this->tiny('a');
        $this->em->flush();

        self::assertSame('a-41', $post->getSlug());
        self::assertLessThanOrEqual(4, \count($this->selects()));
    }

    private function table(): string
    {
        return $this->em->getClassMetadata(PostShortSlug::class)->getTableName();
    }

    public function testUniqueViolationClosesEntityManagerAndFreshOneStartsClean(): void
    {
        $connection = $this->em->getConnection();

        // Simulates a concurrent writer winning the race: takes the generated slug after the subscriber chose it.
        $table = $this->em->getClassMetadata(Post::class)->getTableName();
        $racer = new class($connection, $table) {
            public function __construct(private readonly \Doctrine\DBAL\Connection $connection, private readonly string $table)
            {
            }

            public function onFlush(\Doctrine\ORM\Event\OnFlushEventArgs $args): void
            {
                $this->connection->insert($this->table, ['name' => 'racer', 'slug' => 'hello-world']);
            }
        };
        $this->em->getEventManager()->addEventListener(['onFlush'], $racer);

        $post = new Post();
        $post->setName('Hello World');
        $this->em->persist($post);

        try {
            $this->em->flush();
            self::fail('Expected a unique violation.');
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
        }

        self::assertFalse($this->em->isOpen());
        $this->em->getEventManager()->removeEventListener(['onFlush'], $racer); // the event manager is shared with the fresh EM

        // The retry boundary is a fresh EntityManager; nothing from the failed flush may leak into it.
        $fresh = self::getContainer()->get('doctrine')->resetManager();
        self::assertTrue($fresh->isOpen());
        // onFlush runs before the ORM opens its transaction, so only the racer's row exists.
        self::assertSame(1, (int) $fresh->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$table));

        $retry = new Post();
        $retry->setName('Hello World');
        $fresh->persist($retry);
        $fresh->flush();

        self::assertSame('hello-world-1', $retry->getSlug());
        self::assertSame(2, (int) $fresh->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$table));
        $this->em = $fresh;
    }
}
