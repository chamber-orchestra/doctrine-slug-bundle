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
    private const INSERT_BATCH_SIZE = 256;

    public function __construct(
        private readonly GeneratorInterface $generator,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();

        // a previous flush may have failed before postFlush(); never reuse its candidates
        $this->persisted = [];

        foreach ($this->getScheduledEntityUpdates($em, SlugConfiguration::class) as $change) {
            $this->process($change);
        }

        $insertions = $this->getScheduledEntityInsertions($em, SlugConfiguration::class);
        $batch = \count($insertions) > 1;
        $pending = [];
        foreach ($insertions as $change) {
            $item = $this->process($change, $batch);
            if (null === $item) {
                continue;
            }
            $class = RealClass::of($change->entity);
            $pending[$class][] = $item;
            if (self::INSERT_BATCH_SIZE === \count($pending[$class])) {
                $this->assignBatch($em, $class, $pending[$class]);
                unset($pending[$class]);
            }
        }
        foreach ($pending as $class => $items) {
            $this->assignBatch($em, $class, $items);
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
    private function assignBatch(EntityManagerInterface $em, string $class, array $items): void
    {
        $field = $items[0][1]['fieldName'];
        $preferredSlugs = \array_values(\array_unique(\array_column($items, 2)));
        $found = $this->findTaken($em, $class, $field, $preferredSlugs);
        $uow = $em->getUnitOfWork();
        $checked = [];
        foreach ($items as [$args, $mapping, $preferred]) {
            // Bound the extra cache even when every preferred slug has a long collision chain.
            if (\count($checked) > self::MAX_ITERATIONS) {
                $checked = [];
            }
            // Resolve collisions in insertion order: an earlier suffix can take a later preferred slug.
            $slug = isset($found[$preferred]) || isset($this->persisted[$class][$field][$preferred])
                ? $this->makeUniqueSlug($em, $args->entity, $mapping, $preferred, $checked)
                : $preferred;
            $this->setFieldValue($em, $args->entity, $field, $slug);
            $uow->recomputeSingleEntityChangeSet($args->getClassMetadata(), $args->entity);
        }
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
     * @param SlugMapping             $mapping
     * @param array<int|string, bool> $checked Database occupancy shared only by inserts of the same class and field
     */
    private function makeUniqueSlug(EntityManagerInterface $em, object $entity, array $mapping, string $preferredSlug, array &$checked = []): string
    {
        $fieldName = $mapping['fieldName'];
        $length = $mapping['length'];
        $class = RealClass::of($entity);
        $taken = $this->persisted[$class][$fieldName] ?? [];

        // Look up the real candidates (preferred, then suffixed ones) in growing batches with an indexable
        // equality IN (...); a prefix LIKE degenerates to '%' on short columns and loads the whole column.
        $maxIterations = self::MAX_ITERATIONS;
        $i = 0;
        $size = 8;
        while ($i <= $maxIterations) {
            $batch = [];
            $tooShort = null;
            for ($n = 0; $n < $size && $i <= $maxIterations; ++$n, ++$i) {
                $suffix = $i > 0 ? $mapping['separator'].$i : '';
                if (null !== $length && \mb_strlen($suffix) > $length) {
                    $tooShort = $suffix;
                    break;
                }
                $candidate = $preferredSlug.$suffix;
                if (null !== $length && \mb_strlen($candidate) > $length) {
                    $candidate = \mb_substr($preferredSlug, 0, \mb_strlen($preferredSlug) - (\mb_strlen($candidate) - $length)).$suffix;
                }
                $batch[] = $candidate;
            }

            $unknown = [];
            foreach ($batch as $candidate) {
                if (!isset($taken[$candidate]) && !isset($checked[$candidate])) {
                    $unknown[] = $candidate;
                }
            }
            if ([] !== $unknown) {
                $found = $this->findTaken($em, $class, $fieldName, $unknown, $entity);
                foreach ($unknown as $candidate) {
                    $checked[$candidate] = isset($found[$candidate]);
                }
            }
            foreach ($batch as $candidate) {
                if (!isset($taken[$candidate]) && !$checked[$candidate]) {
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
     * @return array<int|string, true>
     */
    private function findTaken(EntityManagerInterface $em, string $class, string $fieldName, array $candidates, ?object $entity = null): array
    {
        /** @var EntityRepository<object> $er */
        $er = $em->getRepository($class);
        $qb = $er->createQueryBuilder('n');
        $qb->select('n.'.$fieldName.' as slug')
            ->where($qb->expr()->in('n.'.$fieldName, ':candidates'))
            ->setParameter('candidates', $candidates, ArrayParameterType::STRING);
        $uow = $em->getUnitOfWork();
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
