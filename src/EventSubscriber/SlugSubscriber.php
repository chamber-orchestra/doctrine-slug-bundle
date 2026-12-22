<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\DoctrineSlugBundle\EventSubscriber;

use ChamberOrchestra\DoctrineSlugBundle\Exception\RuntimeException;
use ChamberOrchestra\DoctrineSlugBundle\Mapping\Configuration\SlugConfiguration;
use ChamberOrchestra\DoctrineSlugBundle\Slug\Generator\GeneratorInterface;
use ChamberOrchestra\DoctrineSlugBundle\Util\RealClass;
use ChamberOrchestra\MetadataBundle\EventSubscriber\AbstractDoctrineListener;
use ChamberOrchestra\MetadataBundle\Helper\MetadataArgs;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * @phpstan-import-type SlugMapping from SlugConfiguration
 *
 * @phpstan-type PendingSlug array{MetadataArgs, SlugMapping, string}
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
class SlugSubscriber extends AbstractDoctrineListener
{
    /** @var array<string, array<string, array<int|string, true>>> */
    private array $persisted = [];

    private const MAX_ITERATIONS = 1000;
    private const BATCH_SIZE = 256;
    private const MAX_PREFETCH_ROUNDS = 8;

    public function __construct(
        private readonly GeneratorInterface $generator,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();

        // a previous flush may have failed before postFlush(); never reuse its candidates
        $this->persisted = [];

        $this->processChanges($em, $this->getScheduledEntityUpdates($em, SlugConfiguration::class), true);
        $this->processChanges($em, $this->getScheduledEntityInsertions($em, SlugConfiguration::class), false);
    }

    /** @param MetadataArgs[] $changes */
    private function processChanges(EntityManagerInterface $em, array $changes, bool $updates): void
    {
        if (\count($changes) <= 1) {
            foreach ($changes as $change) {
                $this->process($change);
            }

            return;
        }

        $pending = [];
        $identifiers = [];
        foreach ($changes as $change) {
            $class = RealClass::of($change->entity);
            if ($updates) {
                $meta = $change->getClassMetadata();
                $key = $meta->isIdentifierComposite ? null : $meta->getSingleIdentifierFieldName();
                // Only compare native integer owners. Other identifiers keep the
                // row-specific DQL exclusion, including composite and custom types.
                if (null === $key || !\in_array($meta->getTypeOfField($key), [Types::INTEGER, Types::SMALLINT], true)
                    || !\is_int($em->getUnitOfWork()->getEntityIdentifier($change->entity)[$key])) {
                    // Assigned IDs may mix integers and numeric strings in one class.
                    // Resolve earlier rows before this one takes a preferred slug.
                    if (isset($pending[$class])) {
                        $this->assignBatch($em, $class, $pending[$class], $identifiers[$class]);
                        unset($pending[$class]);
                    }
                    $this->process($change);
                    continue;
                }
                $identifiers[$class] = $key;
            }
            $item = $this->process($change, true);
            if (null === $item) {
                continue;
            }
            $pending[$class][] = $item;
            if (self::BATCH_SIZE === \count($pending[$class])) {
                $this->assignBatch($em, $class, $pending[$class], $identifiers[$class] ?? null);
                unset($pending[$class]);
            }
        }
        foreach ($pending as $class => $items) {
            $this->assignBatch($em, $class, $items, $identifiers[$class] ?? null);
        }
    }

    public function postFlush(): void
    {
        $this->persisted = [];
    }

    /** @return PendingSlug|null */
    private function process(MetadataArgs $args, bool $batch = false): ?array
    {
        $em = $args->entityManager;
        $entity = $args->entity;
        $meta = $args->getClassMetadata();
        $config = $args->configuration;

        $uow = $em->getUnitOfWork();
        $changeSet = $uow->getEntityChangeSet($entity);

        $needRecomputeChangeSet = false;
        \assert($config instanceof SlugConfiguration);
        $fields = $config->getSluggableFields();
        foreach ($fields as $field => $mapping) {
            // use changed value first
            if (!isset($changeSet[$mapping['source']])) {
                continue;
            }

            // pass manual changes for field
            /** @var array{0: mixed, 1: mixed} $fieldChange */
            $fieldChange = $changeSet[$field] ?? [null, null];
            [$old, $new] = $fieldChange;
            if (null !== $old && $old !== $new) {
                continue;
            }

            /** @var array{0: mixed, 1: mixed} $sourceChange */
            $sourceChange = $changeSet[$mapping['source']];
            [$old, $new] = $sourceChange;
            if (null !== $old && false === $mapping['update']) {
                continue;
            }

            $needRecomputeChangeSet = true;
            if (null === $new) {
                $this->setFieldValue($em, $entity, $mapping['fieldName'], null);
                continue;
            }

            $preferred = $this->generate($em, $entity, $mapping);
            // Multiple mappings can depend on each other. Resolve those immediately in mapping order.
            if ($batch && 1 === \count($fields)) {
                return [$args, $mapping, $preferred];
            }
            $this->setFieldValue($em, $entity, $mapping['fieldName'], $this->makeUniqueSlug($em, $entity, $mapping, $preferred));
        }

        if ($needRecomputeChangeSet) {
            $uow->recomputeSingleEntityChangeSet($meta, $entity);
        }

        return null;
    }

    /**
     * @param class-string                $class
     * @param non-empty-list<PendingSlug> $items
     */
    private function assignBatch(EntityManagerInterface $em, string $class, array $items, ?string $identifier): void
    {
        $field = $items[0][1]['fieldName'];
        $bases = \array_column($items, 2);
        $preferredSlugs = \array_values(\array_unique($bases));
        $found = $this->findTaken($em, $class, $field, $preferredSlugs, identifier: $identifier);
        $uow = $em->getUnitOfWork();
        $owners = [];
        if (null !== $identifier) {
            foreach ($items as [$args]) {
                /** @var int $id */
                $id = $uow->getEntityIdentifier($args->entity)[$identifier];
                $owners[] = $id;
            }
        }
        $checked = [];
        $next = [];
        if ([] !== $found || \count($preferredSlugs) !== \count($items) || isset($this->persisted[$class][$field])) {
            $checked = $this->prefetchSuffixes($em, $class, $items[0][1], $bases, $found, $identifier, $owners);
        }
        foreach ($items as $key => [$args, $mapping, $preferred]) {
            // Bound the extra cache even when every preferred slug has a long collision chain.
            if (\count($checked) > self::MAX_ITERATIONS) {
                $checked = [];
            }
            // Resolve collisions in insertion order: an earlier suffix can take a later preferred slug.
            $slug = $preferred;
            if ((isset($found[$preferred]) && $found[$preferred] !== ($owners[$key] ?? null)) || isset($this->persisted[$class][$field][$preferred])) {
                // An earlier update may have skipped a suffix owned by this row.
                $next[$preferred] = null === $identifier ? ($next[$preferred] ?? 1) : 1;
                $slug = $this->makeUniqueSlug($em, $args->entity, $mapping, $preferred, $checked, $next[$preferred], $identifier);
            }
            $this->setFieldValue($em, $args->entity, $field, $slug);
            $uow->recomputeSingleEntityChangeSet($args->getClassMetadata(), $args->entity);
        }
    }

    /**
     * Prefetch one suffix per expected collision together, without reserving it.
     * Keep looking in parallel while several bases still collide and the cache has room.
     * Longer chains use the existing exponentially growing lookup windows.
     *
     * @param class-string                $class
     * @param SlugMapping                 $mapping
     * @param list<string>                $preferred
     * @param array<int|string, true|int> $found
     * @param list<int>                   $owners
     *
     * @return array<int|string, bool|int>
     */
    private function prefetchSuffixes(EntityManagerInterface $em, string $class, array $mapping, array $preferred, array $found, ?string $identifier, array $owners): array
    {
        $field = $mapping['fieldName'];
        $pending = [];
        foreach ($preferred as $key => $base) {
            if ((isset($found[$base]) && $found[$base] !== ($owners[$key] ?? null)) || isset($this->persisted[$class][$field][$base])) {
                $pending[$key] = $base;
            }
            $found[$base] = true;
        }

        $checked = [];
        $offsets = [];
        for ($round = 0; $round < self::MAX_PREFETCH_ROUNDS && [] !== $pending; ++$round) {
            if (($round >= 2 && \count($pending) < 3) || \count($checked) + \count($pending) > self::MAX_ITERATIONS) {
                break;
            }
            $suffixes = [];
            foreach ($pending as $key => $base) {
                $offsets[$base] ??= 0;
                $candidate = self::candidate($base, $mapping, ++$offsets[$base]);
                if (null !== $candidate) {
                    $suffixes[$key] = $candidate;
                }
            }
            if ([] === $suffixes) {
                break;
            }
            $blocked = $this->findTaken($em, $class, $field, \array_values(\array_unique($suffixes)), identifier: $identifier);
            $retry = [];
            foreach ($suffixes as $key => $candidate) {
                $checked[$candidate] = $blocked[$candidate] ?? false;
                if ((isset($blocked[$candidate]) && $blocked[$candidate] !== ($owners[$key] ?? null)) || isset($this->persisted[$class][$field][$candidate])) {
                    $retry[$key] = $pending[$key];
                }
            }
            $pending = $retry;
        }

        return $checked;
    }

    /** @param SlugMapping $mapping */
    private static function candidate(string $base, array $mapping, int $index): ?string
    {
        $suffix = 0 === $index ? '' : $mapping['separator'].$index;
        $length = $mapping['length'];
        if (null !== $length) {
            $available = $length - \mb_strlen($suffix);
            if ($available < 0) {
                return null;
            }
            if (\mb_strlen($base) > $available) {
                return \mb_substr($base, 0, $available).$suffix;
            }
        }

        return $base.$suffix;
    }

    /**
     * @param SlugMapping $mapping
     */
    private function generate(EntityManagerInterface $em, object $entity, array $mapping): string
    {
        $meta = $em->getClassMetadata(RealClass::of($entity));
        $raw = $meta->getFieldValue($entity, $mapping['source']);
        $value = \is_string($raw) ? $raw : (string) ($raw instanceof \Stringable ? $raw : '');

        $slug = $this->generator->generate($value, $mapping['separator'], $mapping['length']);
        $length = $mapping['length'];

        return null !== $length && \mb_strlen($slug) > $length ? \mb_substr($slug, 0, $length) : $slug;
    }

    /**
     * @param SlugMapping                 $mapping
     * @param array<int|string, bool|int> $checked Database occupancy or owner ID within this batch
     * @param int                         $next    Lowest index not yet consumed by this base in the batch
     */
    private function makeUniqueSlug(
        EntityManagerInterface $em,
        object $entity,
        array $mapping,
        string $preferredSlug,
        array &$checked = [],
        int &$next = 0,
        ?string $identifier = null,
    ): string {
        $fieldName = $mapping['fieldName'];
        $length = $mapping['length'];
        $class = RealClass::of($entity);
        $taken = $this->persisted[$class][$fieldName] ?? [];
        $owner = null === $identifier ? null : $em->getUnitOfWork()->getEntityIdentifier($entity)[$identifier];

        // Look up the real candidates (preferred, then suffixed ones) in growing batches with an indexable
        // equality IN (...); a prefix LIKE degenerates to '%' on short columns and loads the whole column.
        $maxIterations = self::MAX_ITERATIONS;
        $i = $next;
        $size = 8;
        while ($i <= $maxIterations) {
            $batch = [];
            $tooShort = null;
            for ($n = 0; $n < $size && $i <= $maxIterations; ++$n, ++$i) {
                $candidate = self::candidate($preferredSlug, $mapping, $i);
                if (null === $candidate) {
                    $tooShort = $mapping['separator'].$i;
                    break;
                }
                if (isset($taken[$candidate]) || (false !== ($checked[$candidate] ?? false) && $checked[$candidate] !== $owner)) {
                    continue;
                }
                // A previously verified candidate is usable once all earlier ones are taken.
                if ([] === $batch && isset($checked[$candidate])) {
                    $next = $i + 1;

                    return $candidate;
                }
                $batch[$i] = $candidate;
            }

            $unknown = [];
            foreach ($batch as $candidate) {
                if (!isset($checked[$candidate])) {
                    $unknown[] = $candidate;
                }
            }
            if ([] !== $unknown) {
                $found = $this->findTaken($em, $class, $fieldName, $unknown, $entity, $identifier);
                foreach ($unknown as $candidate) {
                    $checked[$candidate] = $found[$candidate] ?? false;
                }
            }
            foreach ($batch as $index => $candidate) {
                if (false === $checked[$candidate] || $checked[$candidate] === $owner) {
                    $next = $index + 1;

                    return $candidate;
                }
            }

            if (null !== $tooShort) {
                throw new RuntimeException(\sprintf('Slug column length %d is too short for suffix "%s".', $length, $tooShort));
            }
            $size *= 2;
        }

        throw new RuntimeException(\sprintf('Could not generate a unique slug for "%s" after %d attempts.', $preferredSlug, $maxIterations));
    }

    /**
     * @param class-string $class
     * @param list<string> $candidates
     *
     * @return array<int|string, true|int>
     */
    private function findTaken(EntityManagerInterface $em, string $class, string $fieldName, array $candidates, ?object $entity = null, ?string $identifier = null): array
    {
        /** @var EntityRepository<object> $er */
        $er = $em->getRepository($class);
        $qb = $er->createQueryBuilder('n');
        $qb->select('n.'.$fieldName.' as slug')
            ->where($qb->expr()->in('n.'.$fieldName, ':candidates'))
            ->setParameter('candidates', $candidates, ArrayParameterType::STRING);
        $uow = $em->getUnitOfWork();
        if (null !== $identifier) {
            $qb->addSelect('n.'.$identifier.' AS ownerId');
            /** @var list<array{slug: string, ownerId: int}> $rows */
            $rows = $qb->getQuery()->getArrayResult();
            $owners = [];
            foreach ($rows as $row) {
                // Duplicate data must never be treated as owned exclusively by this row.
                $owners[$row['slug']] = isset($owners[$row['slug']]) ? true : $row['ownerId'];
            }

            return $owners;
        }
        if (null !== $entity && $uow->isScheduledForUpdate($entity)) {
            // Exclude only this row, including when the identifier spans multiple fields.
            $meta = $em->getClassMetadata($class);
            $other = $qb->expr()->orX();
            foreach ($uow->getEntityIdentifier($entity) as $field => $value) {
                $parameter = 'current_'.$field;
                $other->add($qb->expr()->neq('n.'.$field, ':'.$parameter));
                $qb->setParameter($parameter, $value, $meta->getTypeOfField($field));
            }
            $qb->andWhere($other);
        }
        /** @var list<string> $rows */
        $rows = \array_column($qb->getQuery()->getArrayResult(), 'slug');

        return \array_fill_keys($rows, true);
    }

    private function setFieldValue(EntityManagerInterface $em, object $entity, string $fieldName, ?string $slug): void
    {
        $meta = $em->getClassMetadata($class = RealClass::of($entity));
        $meta->setFieldValue($entity, $fieldName, $slug);

        if (null !== $slug) {
            $this->persisted[$class][$fieldName][$slug] = true;
        }
    }
}
