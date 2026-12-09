<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 razkkman (https://github.com/razkkman/mesh_federation)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\MeshFederation\AppInfo;

use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\MeshFederation\Listener\LoadAdditionalScriptsListener;
use OCA\MeshFederation\Listener\NextcloudFileListener;
use OCA\MeshFederation\Listener\NextcloudShareListener;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\IGroupManager;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Share\Events\ShareCreatedEvent;
use OCP\Share\Events\ShareDeletedEvent;

class Application extends App implements IBootstrap {
    public const APP_ID = 'mesh_federation';

    public function __construct(array $urlParams = []) {
        parent::__construct(self::APP_ID, $urlParams);
    }

    public function register(IRegistrationContext $context): void {
        $context->registerEventListener(
            LoadAdditionalScriptsEvent::class,
            LoadAdditionalScriptsListener::class
        );
        $context->registerEventListener(
            ShareCreatedEvent::class,
            NextcloudShareListener::class
        );
        $context->registerEventListener(
            ShareDeletedEvent::class,
            NextcloudShareListener::class
        );
        $context->registerEventListener(
            BeforeNodeDeletedEvent::class,
            NextcloudFileListener::class
        );
        $context->registerEventListener(
            NodeWrittenEvent::class,
            NextcloudFileListener::class
        );
    }

    public function boot(IBootContext $context): void {
        $container = $context->getServerContainer();
        $user = $container->get(IUserSession::class)->getUser();
        if ($user === null || !$container->get(IGroupManager::class)->isAdmin($user->getUID())) {
            return;
        }
        $navManager = $container->get(INavigationManager::class);
        $navManager->add(function () use ($container): array {
            $urlGen = $container->get(IURLGenerator::class);
            return [
                'id' => self::APP_ID,
                'order' => 50,
                'href' => $urlGen->linkToRoute('mesh_federation.page.index'),
                'icon' => $urlGen->imagePath(self::APP_ID, 'app.svg'),
                'name' => 'Mesh Federation',
            ];
        });
    }
}
