<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\Tests\Listener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\UnitOfWork;
use PHPUnit\Framework\Attributes\CoversClass;
use Sofascore\PurgatoryBundle\Listener\EntityChangeListener;
use Sofascore\PurgatoryBundle\Listener\EntityChangePurgeSwitcher;
use Sofascore\PurgatoryBundle\Listener\Enum\Action;
use Sofascore\PurgatoryBundle\Purger\PurgeRequest;
use Sofascore\PurgatoryBundle\Purger\PurgerInterface;
use Sofascore\PurgatoryBundle\Purger\PurgeSource;
use Sofascore\PurgatoryBundle\RouteProvider\PurgeRoute;
use Sofascore\PurgatoryBundle\RouteProvider\RouteProviderInterface;
use Sofascore\PurgatoryBundle\Test\InteractsWithPurgatory;
use Sofascore\PurgatoryBundle\Tests\Functional\AbstractKernelTestCase;
use Sofascore\PurgatoryBundle\Tests\Functional\EntityChangeListener\Entity\Dummy;
use Sofascore\PurgatoryBundle\Tests\Functional\EntityChangeListener\Entity\DummyParent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[CoversClass(EntityChangeListener::class)]
final class EntityChangeListenerTest extends AbstractKernelTestCase
{
    use InteractsWithPurgatory;

    public function testExpectedUrlsArePurged(): void
    {
        self::initializeApplication(['test_case' => 'EntityChangeListener']);

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');

        $test = new Dummy($name = 'name_'.time());

        $em->persist($test);
        $em->flush();

        self::assertUrlIsPurged('http://localhost/'.$name);
        self::assertUrlIsPurged('http://example.test/foo');
        self::clearPurger();

        $em->remove($test);
        $em->flush();

        self::assertUrlIsPurged('http://localhost/'.$name);
        self::assertUrlIsPurged('http://example.test/foo');
    }

    public function testDuplicateUrlsAreNotPurged(): void
    {
        self::initializeApplication(['test_case' => 'EntityChangeListener']);

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');

        $test1 = new Dummy($name = 'name_'.time());
        $test2 = new DummyParent($test1);

        $em->persist($test1);
        $em->persist($test2);
        $em->flush();

        self::assertCount(2, self::getPurger()->getPurgedRequests());
        self::assertUrlIsPurged('http://localhost/'.$name);
        self::assertUrlIsPurged('http://example.test/foo');
    }

    public function testContextsOfEverySubscriptionBehindAUrlAreKept(): void
    {
        $throttled = new PurgeRoute('route_foo', [], ['throttle' => 8]);
        $immediate = new PurgeRoute('route_foo', [], []);

        $routeProvider = self::createStub(RouteProviderInterface::class);
        $routeProvider->method('supports')->willReturn(true);
        $routeProvider->method('provideRoutesFor')->willReturn([$throttled, $immediate, new PurgeRoute('route_foo', [], ['throttle' => 8])]);
        $urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('http://localhost/foo');
        $purger = $this->createMock(PurgerInterface::class);
        $purger->expects(self::once())
            ->method('purge')
            ->with([new PurgeRequest('http://localhost/foo', $throttled, [['throttle' => 8], []], [new PurgeSource(\stdClass::class, Action::Create)])]);
        $unitOfWork = self::createStub(UnitOfWork::class);
        $unitOfWork->method('getEntityChangeSet')->willReturn([]);
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->method('getClassMetadata')->willReturnCallback(static fn (string $class): ClassMetadata => new ClassMetadata($class));

        $entityChangeListener = new EntityChangeListener(
            [$routeProvider],
            $urlGenerator,
            $purger,
            new EntityChangePurgeSwitcher(),
        );

        $entityChangeListener->postPersist(new PostPersistEventArgs(new \stdClass(), $entityManager));
        $entityChangeListener->process();
    }

    public function testSourcesOfEveryChangeBehindAUrlAreKept(): void
    {
        $route = new PurgeRoute('route_foo', []);
        $post = new \stdClass();
        $otherPost = new \stdClass();
        $comment = new \ArrayObject();

        $routeProvider = self::createStub(RouteProviderInterface::class);
        $routeProvider->method('supports')->willReturn(true);
        $routeProvider->method('provideRoutesFor')->willReturn([$route]);
        $urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('http://localhost/foo');
        $purger = $this->createMock(PurgerInterface::class);
        $purger->expects(self::once())
            ->method('purge')
            ->with([new PurgeRequest('http://localhost/foo', $route, sources: [
                new PurgeSource(\stdClass::class, Action::Update, ['body', 'title']),
                new PurgeSource(\ArrayObject::class, Action::Create, ['text']),
            ])]);
        $unitOfWork = self::createStub(UnitOfWork::class);
        $unitOfWork->method('getEntityChangeSet')->willReturnCallback(static fn (object $entity): array => match ($entity) {
            $post => ['title' => ['a', 'b'], 'body' => ['c', 'd']],
            // the same properties in another order are the same source
            $otherPost => ['body' => ['e', 'f'], 'title' => ['g', 'h']],
            $comment => ['text' => [null, 'i']],
        });
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->method('getClassMetadata')->willReturnCallback(static fn (string $class): ClassMetadata => new ClassMetadata($class));

        $entityChangeListener = new EntityChangeListener(
            [$routeProvider],
            $urlGenerator,
            $purger,
            new EntityChangePurgeSwitcher(),
        );

        $entityChangeListener->postUpdate(new PostUpdateEventArgs($post, $entityManager));
        $entityChangeListener->postUpdate(new PostUpdateEventArgs($otherPost, $entityManager));
        $entityChangeListener->postPersist(new PostPersistEventArgs($comment, $entityManager));
        $entityChangeListener->process();
    }

    public function testSourcesHaveThePropertiesOfTheirRoute(): void
    {
        $title = new PurgeRoute('route_foo', [], properties: ['title']);

        $routeProvider = self::createStub(RouteProviderInterface::class);
        $routeProvider->method('supports')->willReturn(true);
        $routeProvider->method('provideRoutesFor')->willReturn([
            $title,
            new PurgeRoute('route_foo', [], properties: ['body']),
            new PurgeRoute('route_foo', [], properties: ['title']),
            // a route without properties stands for every changed property
            new PurgeRoute('route_foo', []),
        ]);
        $urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('http://localhost/foo');
        $purger = $this->createMock(PurgerInterface::class);
        $purger->expects(self::once())
            ->method('purge')
            ->with([new PurgeRequest('http://localhost/foo', $title, sources: [
                new PurgeSource(\stdClass::class, Action::Update, ['title']),
                new PurgeSource(\stdClass::class, Action::Update, ['body']),
                new PurgeSource(\stdClass::class, Action::Update, ['body', 'title']),
            ])]);
        $unitOfWork = self::createStub(UnitOfWork::class);
        $unitOfWork->method('getEntityChangeSet')->willReturn(['title' => ['a', 'b'], 'body' => ['c', 'd']]);
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->method('getClassMetadata')->willReturnCallback(static fn (string $class): ClassMetadata => new ClassMetadata($class));

        $entityChangeListener = new EntityChangeListener(
            [$routeProvider],
            $urlGenerator,
            $purger,
            new EntityChangePurgeSwitcher(),
        );

        $entityChangeListener->postUpdate(new PostUpdateEventArgs(new \stdClass(), $entityManager));
        $entityChangeListener->process();
    }

    public function testSourcesOfAProxyHaveTheClassOfTheEntity(): void
    {
        $route = new PurgeRoute('route_foo', []);

        $routeProvider = self::createStub(RouteProviderInterface::class);
        $routeProvider->method('supports')->willReturn(true);
        $routeProvider->method('provideRoutesFor')->willReturn([$route]);
        $urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('http://localhost/foo');
        $purger = $this->createMock(PurgerInterface::class);
        $purger->expects(self::once())
            ->method('purge')
            ->with([new PurgeRequest('http://localhost/foo', $route, sources: [new PurgeSource(\stdClass::class, Action::Update, ['title'])])]);
        $unitOfWork = self::createStub(UnitOfWork::class);
        $unitOfWork->method('getEntityChangeSet')->willReturn(['title' => ['a', 'b']]);
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        // like Doctrine, which gives a proxy the metadata of the class it extends
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(\stdClass::class));

        $entityChangeListener = new EntityChangeListener(
            [$routeProvider],
            $urlGenerator,
            $purger,
            new EntityChangePurgeSwitcher(),
        );

        $entityChangeListener->postUpdate(new PostUpdateEventArgs(new class extends \stdClass {}, $entityManager));
        $entityChangeListener->process();
    }

    public function testUrlsAreNotPurgedOnFlushWhenInTransaction(): void
    {
        self::initializeApplication(['test_case' => 'EntityChangeListener', 'config' => 'no_middleware.yaml']);

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');

        $test = new Dummy($name = 'name_'.time());

        $em->persist($test);

        $em->wrapInTransaction(static function () use ($em) {
            $em->flush();
        });

        self::assertNoUrlsArePurged();

        $em->flush();

        self::assertUrlIsPurged('http://localhost/'.$name);
        self::assertUrlIsPurged('http://example.test/foo');
    }

    public function testQueuedPurgeRequestsAreClearedOnKernelReset(): void
    {
        self::initializeApplication(['test_case' => 'EntityChangeListener', 'config' => 'no_middleware.yaml']);

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get('doctrine.orm.entity_manager');

        $em->persist(new Dummy($name = 'name_'.time()));

        $em->wrapInTransaction(static function () use ($em) {
            $em->flush();
        });

        /** @var EntityChangeListener $entityChangeListener */
        $entityChangeListener = self::getContainer()->get('sofascore.purgatory.entity_change_listener');
        $queuedPurgeRequestsReflection = new \ReflectionProperty(EntityChangeListener::class, 'queuedPurgeRequests');
        $sourcesReflection = new \ReflectionProperty(EntityChangeListener::class, 'sources');

        self::assertSame(
            ['http://localhost/'.$name, 'http://example.test/foo'],
            array_keys($queuedPurgeRequestsReflection->getValue($entityChangeListener)),
        );
        self::assertNotEmpty($sourcesReflection->getValue($entityChangeListener));

        self::getContainer()->get('services_resetter')->reset();

        self::assertSame([], $queuedPurgeRequestsReflection->getValue($entityChangeListener));
        self::assertSame([], $sourcesReflection->getValue($entityChangeListener));

        $entityChangeListener->process();

        self::assertNoUrlsArePurged();
    }

    public function testProcessWithNoPurgeRequests(): void
    {
        $urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $purger = $this->createMock(PurgerInterface::class);
        $purger->expects(self::never())->method('purge');

        $entityChangeListener = new EntityChangeListener([], $urlGenerator, $purger, new EntityChangePurgeSwitcher());

        $entityChangeListener->process();
    }

    public function testNothingIsQueuedWhenPurgingIsDisabled(): void
    {
        $routeProvider = $this->createMock(RouteProviderInterface::class);
        $routeProvider->expects(self::never())->method('supports');
        $purger = $this->createMock(PurgerInterface::class);
        $purger->expects(self::never())->method('purge');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('getUnitOfWork');

        $entityChangeListener = new EntityChangeListener(
            [$routeProvider],
            self::createStub(UrlGeneratorInterface::class),
            $purger,
            new EntityChangePurgeSwitcher(false),
        );

        $entityChangeListener->postPersist(new PostPersistEventArgs(new \stdClass(), $entityManager));
        $entityChangeListener->process();
    }

    public function testPurgeRequestsQueuedWhileEnabledAreProcessedWhileDisabled(): void
    {
        $routeProvider = self::createStub(RouteProviderInterface::class);
        $routeProvider->method('supports')->willReturn(true);
        $routeProvider->method('provideRoutesFor')->willReturn([new PurgeRoute('route_foo', [])]);
        $urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('http://localhost/foo');
        $purger = $this->createMock(PurgerInterface::class);
        $purger->expects(self::once())
            ->method('purge')
            ->with([new PurgeRequest('http://localhost/foo', new PurgeRoute('route_foo', []), sources: [new PurgeSource(\stdClass::class, Action::Create)])]);
        $unitOfWork = self::createStub(UnitOfWork::class);
        $unitOfWork->method('getEntityChangeSet')->willReturn([]);
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->method('getClassMetadata')->willReturnCallback(static fn (string $class): ClassMetadata => new ClassMetadata($class));

        $switcher = new EntityChangePurgeSwitcher(true);
        $entityChangeListener = new EntityChangeListener(
            [$routeProvider],
            $urlGenerator,
            $purger,
            $switcher,
        );

        $entityChangeListener->postPersist(new PostPersistEventArgs(new \stdClass(), $entityManager));

        // e.g. a fixture is flushed while the purges queued by the application are still pending
        $switcher->whileDisabled(static fn () => $entityChangeListener->process());

        // the queue was already processed
        $entityChangeListener->process();
    }
}
