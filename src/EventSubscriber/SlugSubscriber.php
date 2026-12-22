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
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
class SlugSubscriber extends AbstractDoctrineListener
{
    /** @var array<string, array<string, list<string>>> */
    private array $persisted = [];

    private const MAX_ITERATIONS = 1000;

    public function __construct(
        private readonly GeneratorInterface $generator,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();

        // a previous flush may have failed before postFlush(); never reuse its candidates
        $this->persisted = [];

        $changes = \array_merge(
            $this->getScheduledEntityUpdates($em, $class = SlugConfiguration::class),
            $this->getScheduledEntityInsertions($em, $class)
        );

        foreach ($changes as $change) {
            $this->process($change);
        }
    }

    public function postFlush(): void
    {
        $this->persisted = [];
    }

    private function process(MetadataArgs $args): void
    {
        $em = $args->entityManager;
        $entity = $args->entity;
        $meta = $args->getClassMetadata();
        $config = $args->configuration;

        $uow = $em->getUnitOfWork();
        $changeSet = $uow->getEntityChangeSet($entity);

        $needRecomputeChangeSet = false;
        \assert($config instanceof SlugConfiguration);
        foreach ($config->getSluggableFields() as $field => $mapping) {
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

            $this->setFieldValue($em, $entity, $mapping['fieldName'], $this->generate($em, $entity, $mapping));
        }

        if ($needRecomputeChangeSet) {
            $uow->recomputeSingleEntityChangeSet($meta, $entity);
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
        $slug = $this->makeUniqueSlug($em, $entity, $mapping, $slug);

        return $slug;
    }

    /**
     * @param SlugMapping $mapping
     */
    private function makeUniqueSlug(EntityManagerInterface $em, object $entity, array $mapping, string $preferredSlug): string
    {
        $fieldName = $mapping['fieldName'];
        $length = $mapping['length'];
        $class = RealClass::of($entity);
        $taken = \array_flip($this->persisted[$class][$fieldName] ?? []);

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

            $free = \array_values(\array_filter($batch, static fn (string $c): bool => !isset($taken[$c])));
            if ([] !== $free) {
                /** @var EntityRepository<object> $er */
                $er = $em->getRepository($class);
                $qb = $er->createQueryBuilder('n');
                $qb->select('n.'.$fieldName.' as slug')
                    ->where($qb->expr()->in('n.'.$fieldName, ':candidates'))
                    ->setParameter('candidates', $free, ArrayParameterType::STRING);
                $uow = $em->getUnitOfWork();
                if ($uow->isScheduledForUpdate($entity)) {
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
                $found = \array_flip($rows);
                foreach ($free as $candidate) {
                    if (!isset($found[$candidate])) {
                        return $candidate;
                    }
                }
            }

            if (null !== $tooShort) {
                throw new RuntimeException(\sprintf('Slug column length %d is too short for suffix "%s".', $length, $tooShort));
            }
            $size *= 2;
        }

        throw new RuntimeException(\sprintf('Could not generate a unique slug for "%s" after %d attempts.', $preferredSlug, $maxIterations));
    }

    private function setFieldValue(EntityManagerInterface $em, object $entity, string $fieldName, ?string $slug): void
    {
        $meta = $em->getClassMetadata($class = RealClass::of($entity));
        $meta->setFieldValue($entity, $fieldName, $slug);

        if (null !== $slug) {
            $this->persisted[$class][$fieldName][] = $slug;
        }
    }
}
