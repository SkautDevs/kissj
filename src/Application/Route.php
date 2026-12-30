<?php

declare(strict_types=1);

namespace kissj\Application;

use kissj\Deal\DealApiController;
use kissj\Deal\DealController;
use kissj\Device\DeviceApiController;
use kissj\Device\DevicePairingController;
use kissj\Entry\EntryController;
use kissj\Middleware\ShowFoodStatsAllowedOnly;
use kissj\Participant\Admin\AdminJsonController;
use kissj\ParticipantVendor\ParticipantVendorController;
use kissj\Event\EventController;
use kissj\Export\ExportController;
use kissj\Middleware\AddCorsHeaderForAppDomainsMiddleware;
use kissj\Middleware\AdminsOnlyMiddleware;
use kissj\Middleware\ApiClientMiddleware;
use kissj\Middleware\ApiEventRequiredMiddleware;
use kissj\Middleware\ApiRefusalMiddleware;
use kissj\Middleware\BadgesAllowedOnlyMiddleware;
use kissj\Middleware\DevicePairingAllowedOnlyMiddleware;
use kissj\Middleware\DeviceSessionMiddleware;
use kissj\Middleware\EventRequiredMiddleware;
use kissj\Middleware\FailedEmailWarningMiddleware;
use kissj\Middleware\CheckLeaderParticipants;
use kissj\Middleware\ChoosedRoleOnlyMiddleware;
use kissj\Middleware\CrossSiteRequestMiddleware;
use kissj\Middleware\LoggedOnlyMiddleware;
use kissj\Middleware\RoleChoosableOnlyMiddleware;
use kissj\Middleware\NonLoggedOnlyMiddleware;
use kissj\Middleware\OpenCorsMiddleware;
use kissj\Middleware\LockedStatusOnlyMiddleware;
use kissj\Middleware\OpenStatusOnlyMiddleware;
use kissj\Middleware\OwnerTicketTransferAllowedOnlyMiddleware;
use kissj\Middleware\PaidCancelledStatusOnlyMiddleware;
use kissj\Middleware\PaidProgrammesAllowedOnlyMiddleware;
use kissj\Middleware\PaidStatusOnlyMiddleware;
use kissj\Middleware\ParticipantOwnerOrAdminMiddleware;
use kissj\Middleware\PatrolLeadersOnlyMiddleware;
use kissj\Middleware\ProgrammeAdminsOnlyMiddleware;
use kissj\Middleware\RequestTooLargeMiddleware;
use kissj\Middleware\SubcampAssignmentAllowedOnlyMiddleware;
use kissj\Middleware\TechnicalTeamLeadersOnlyMiddleware;
use kissj\Middleware\TroopLeadersOnlyMiddleware;
use kissj\Middleware\TroopParticipantsOnlyMiddleware;
use kissj\Middleware\WebRefusalMiddleware;
use kissj\Order\OrderAdminController;
use kissj\Participant\Admin\AdminEventController;
use kissj\Participant\Admin\AdminParticipantController;
use kissj\Participant\Admin\AdminPaymentController;
use kissj\Participant\Admin\AdminTroopController;
use kissj\Participant\ParticipantApiController;
use kissj\Participant\ParticipantController;
use kissj\Participant\Patrol\PatrolController;
use kissj\Participant\TechnicalTeam\TechnicalTeamController;
use kissj\Participant\Troop\TroopController;
use kissj\Programme\Image\ProgrammeImageAdminController;
use kissj\Programme\Image\ProgrammeImageController;
use kissj\Programme\Place\ProgrammePlaceAdminController;
use kissj\Programme\ProgrammeAdminController;
use kissj\Programme\ProgrammeApiController;
use kissj\Programme\ProgrammeSectionAdminController;
use kissj\Skautis\SkautisController;
use kissj\User\UserController;
use Psr\Container\ContainerInterface;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

class Route
{
    /**
     * @param App<ContainerInterface> $app
     * @return App<ContainerInterface>
     */
    public function addRoutesInto(App $app): App
    {
        $app->redirect($this->getBasePathSlashPrefixed($app), $app->getBasePath() . '/v2/kissj/events', 301);

        $app->group($app->getBasePath() . '/v2', function (RouteCollectorProxy $app) {
            $app->redirect('', $app->getBasePath() . '/v2/kissj', 301);

            $app->group('/kissj', function (RouteCollectorProxy $app) {
                /*
                $app->get('/createEvent', function (Request $request, Response $response) {
                    return $this->get('view')->render(
                        $response,
                        'kissj/createEvent.twig',
                        ['banks' => $this->banks->getBanks()],
                    );
                })->setName('createEvent')->add($helper['loggedOnly']);

                $app->post('/createEvent', EventController::class.'createEvent')
                    ->add($helper['loggedOnly'])
                    ->setName('postCreateEvent');
                */
                $app->get('/events', EventController::class . '::list')
                    ->setName('eventList');

                $app->post('/skautisRedirect', SkautisController::class . '::redirectFromSkautis')
                    ->setName('skautisRedirect');
            });

            $app->group('/event/{eventSlug}', function (RouteCollectorProxy $app) {
                $app->get('', UserController::class . '::landing')->setName('landing');

                $app->get('/login', UserController::class . '::login')->add(NonLoggedOnlyMiddleware::class)
                    ->setName('loginAskEmail');

                $app->post('/login', UserController::class . '::sendLoginEmail')
                    ->add(NonLoggedOnlyMiddleware::class)
                    ->setName('sendLoginEmail');

                $app->get('/loginAfterLinkSent', UserController::class . '::showAfterLinkSent')
                    ->add(NonLoggedOnlyMiddleware::class)
                    ->setName('loginAfterLinkSent');

                $app->get('/tryLogin/{token}', UserController::class . '::tryLoginWithToken')
                    ->setName('loginWithToken');

                $app->get('/logout', UserController::class . '::logout')
                    ->add(LoggedOnlyMiddleware::class)
                    ->setName('logout');

                $app->get('/loginHelp', UserController::class . '::showLoginHelp')
                    ->setName('loginHelp');

                $app->get('/chooseRole', UserController::class . '::chooseRole')
                    ->add(LoggedOnlyMiddleware::class)
                    ->add(RoleChoosableOnlyMiddleware::class)
                    ->setName('chooseRole');

                $app->post('/setRole', UserController::class . '::setRole')
                    ->add(LoggedOnlyMiddleware::class)
                    ->add(RoleChoosableOnlyMiddleware::class)
                    ->setName('setRole');

                $app->group('', function (RouteCollectorProxy $app) {
                    $app->get('/showFile/{filename}', ParticipantController::class . '::downloadFile')
                        ->setName('show-file')
                        ->add(ParticipantOwnerOrAdminMiddleware::class);

                    $app->group('/patrol', function (RouteCollectorProxy $app) {
                        $app->get('/participant/{participantId}/show', PatrolController::class . '::showParticipant')
                            ->setName('p-show')
                            ->add(CheckLeaderParticipants::class);

                        $app->group('', function (RouteCollectorProxy $app) {
                            $app->get('/closeRegistration', PatrolController::class . '::showCloseRegistration')
                                ->setName('pl-showCloseRegistration');

                            $app->post('/closeRegistration', PatrolController::class . '::closeRegistration')
                                ->setName('pl-closeRegistration');

                            $app->get('/addParticipant', PatrolController::class . '::showAddParticipant')
                                ->setName('pl-showAddParticipant');

                            $app->post('/addParticipant', PatrolController::class . '::addParticipant')
                                ->setName('pl-addParticipant');

                            $app->get('/addFromSkautis', PatrolController::class . '::showAddFromSkautis')
                                ->setName('pl-showAddFromSkautis');

                            $app->post('/addFromSkautis', PatrolController::class . '::addFromSkautis')
                                ->setName('pl-addFromSkautis');

                            $app->group('/participant/{participantId}', function (RouteCollectorProxy $app) {
                                $app->get(
                                    '/showChangeDetails',
                                    PatrolController::class . '::showChangeDetailsPatrolParticipant',
                                )->setName('p-showChangeDetails');

                                $app->post(
                                    '/changeDetails',
                                    PatrolController::class . '::changeDetailsPatrolParticipant',
                                )->setName('p-changeDetails');

                                $app->get('/showDelete', PatrolController::class . '::showDeleteParticipant')
                                    ->setName('p-showDelete');

                                $app->post('/delete', PatrolController::class . '::deleteParticipant')
                                    ->setName('p-delete');
                            })->add(CheckLeaderParticipants::class);
                        })->add(OpenStatusOnlyMiddleware::class);
                    })->add(PatrolLeadersOnlyMiddleware::class);

                    $app->group('/technical-team', function (RouteCollectorProxy $app) {
                        $app->get(
                            '/participant/{participantId}/show',
                            TechnicalTeamController::class . '::showParticipant',
                        )
                            ->setName('ttp-show')
                            ->add(CheckLeaderParticipants::class);

                        $app->group('', function (RouteCollectorProxy $app) {
                            $app->get('/closeRegistration', TechnicalTeamController::class . '::showCloseRegistration')
                                ->setName('ttl-showCloseRegistration');

                            $app->post('/closeRegistration', TechnicalTeamController::class . '::closeRegistration')
                                ->setName('ttl-closeRegistration');

                            $app->get('/addParticipant', TechnicalTeamController::class . '::showAddParticipant')
                                ->setName('ttl-showAddParticipant');

                            $app->post('/addParticipant', TechnicalTeamController::class . '::addParticipant')
                                ->setName('ttl-addParticipant');

                            $app->group('/participant/{participantId}', function (RouteCollectorProxy $app) {
                                $app->get(
                                    '/showChangeDetails',
                                    TechnicalTeamController::class . '::showChangeDetailsParticipant',
                                )
                                    ->setName('ttp-showChangeDetails');

                                $app->post(
                                    '/changeDetails',
                                    TechnicalTeamController::class . '::changeDetailsParticipant',
                                )
                                    ->setName('ttp-changeDetails');

                                $app->get('/showDelete', TechnicalTeamController::class . '::showDeleteParticipant')
                                    ->setName('ttp-showDelete');

                                $app->post('/delete', TechnicalTeamController::class . '::deleteParticipant')
                                    ->setName('ttp-delete');
                            })->add(CheckLeaderParticipants::class);
                        })->add(OpenStatusOnlyMiddleware::class);

                        $app->group('/participant/{participantId}', function (RouteCollectorProxy $app) {
                            $app->get(
                                '/showChangeDetailsAfterLock',
                                TechnicalTeamController::class . '::showChangeDetailsAfterLockParticipant',
                            )
                                ->setName('ttp-showChangeDetailsAfterLock');

                            $app->post(
                                '/changeDetailsAfterLock',
                                TechnicalTeamController::class . '::changeDetailsAfterLockParticipant',
                            )
                                ->setName('ttp-changeDetailsAfterLock');
                        })->add(CheckLeaderParticipants::class)->add(LockedStatusOnlyMiddleware::class);
                    })->add(TechnicalTeamLeadersOnlyMiddleware::class);

                    $app->group('/troop', function (RouteCollectorProxy $app) {
                        $app->post(
                            '/tieParticipantToTroopByLeader',
                            TroopController::class . '::tieParticipantToTroopByLeader',
                        )
                            ->setName('tie-tp-by-tl')
                            ->add(TroopLeadersOnlyMiddleware::class)
                            ->add(OpenStatusOnlyMiddleware::class);

                        $app->post(
                            '/tieParticipantToTroopByParticipant',
                            TroopController::class . '::tieParticipantToTroopByParticipant',
                        )
                            ->setName('tie-tp-by-tp')
                            ->add(TroopParticipantsOnlyMiddleware::class);

                        $app->group('/participant/{participantId}', function (RouteCollectorProxy $app) {
                            $app->get('/show', TroopController::class . '::showParticipant')
                                ->setName('tp-show');

                            $app->get('/showUntie', TroopController::class . '::showUntieParticipant')
                                ->setName('tp-showUntie')
                                ->add(OpenStatusOnlyMiddleware::class);

                            $app->post('/untie', TroopController::class . '::untieParticipant')
                                ->setName('tp-untie')
                                ->add(OpenStatusOnlyMiddleware::class);
                        })->add(CheckLeaderParticipants::class);
                    });

                    $app->group('/participant', function (RouteCollectorProxy $app) {
                        $app->get('/dashboard', ParticipantController::class . '::showDashboard')
                            ->setName('dashboard');

                        $app->get('/download/receipt', ParticipantController::class . '::downloadReceipt')
                            ->setName('downloadReceipt')
                            ->add(PaidCancelledStatusOnlyMiddleware::class);

                        $app->group('', function (RouteCollectorProxy $app) {
                            $app->get('/showChangeDetails', ParticipantController::class . '::showDetailsChangeable')
                                ->setName('showDetailsChangeable');

                            $app->post('/changeDetails', ParticipantController::class . '::changeDetails')
                                ->setName('changeDetails');

                            $app->get('/closeRegistration', ParticipantController::class . '::showCloseRegistration')
                                ->setName('showCloseRegistration');

                            $app->post('/closeRegistration', ParticipantController::class . '::closeRegistration')
                                ->setName('confirmCloseRegistration');
                        })->add(OpenStatusOnlyMiddleware::class);

                        $app->group('', function (RouteCollectorProxy $app) {
                            $app->get(
                                '/showChangeDetailsAfterLock',
                                ParticipantController::class . '::showDetailsChangeableAfterLock',
                            )
                                ->setName('showDetailsChangeableAfterLock');

                            $app->post(
                                '/changeDetailsAfterLock',
                                ParticipantController::class . '::changeDetailsAfterLock',
                            )
                                ->setName('changeDetailsAfterLock');
                        })->add(LockedStatusOnlyMiddleware::class);

                        $app->group('', function (RouteCollectorProxy $app) {
                            $app->get('/showTransferTicket', ParticipantController::class . '::showTransferTicket')
                                ->setName('showTransferTicket');

                            $app->post('/transferTicket', ParticipantController::class . '::transferTicket')
                                ->setName('transferTicket');
                        })->add(PaidStatusOnlyMiddleware::class)
                            ->add(OwnerTicketTransferAllowedOnlyMiddleware::class);

                        $app->group('', function (RouteCollectorProxy $app) {
                            $app->post('/pairing', DevicePairingController::class . '::pair')
                                ->setName('pairDevice');

                            // the page is the answer to the POST, its language links and a reopened address come here
                            $app->get('/appLogin', DevicePairingController::class . '::showLogin')
                                ->setName('showAppLogin');

                            $app->post('/appLogin', DevicePairingController::class . '::createLogin')
                                ->setName('createAppLogin');

                            $app->post('/appOpen', DevicePairingController::class . '::open')
                                ->setName('openApp');

                            $app->post('/appDisconnect', DevicePairingController::class . '::disconnect')
                                ->setName('disconnectDevices');
                        })->add(DevicePairingAllowedOnlyMiddleware::class);
                    });
                })->add(LoggedOnlyMiddleware::class)->add(ChoosedRoleOnlyMiddleware::class);

                $app->group('/admin', function (RouteCollectorProxy $app) {
                    $app->get('/dashboard', AdminEventController::class . '::showDashboard')
                        ->setName('admin-dashboard');

                    $app->group('/{participantId}', function (RouteCollectorProxy $app) {
                        $app->get('/mend', AdminParticipantController::class . '::mendParticipant')
                            ->setName('admin-mend-participant');

                        $app->post('/uncancel', AdminParticipantController::class . '::uncancel')
                            ->setName('admin-uncancel-participant');

                        $app->post('/entry', EntryController::class . '::entryFromAdmin')
                            ->setName('admin-entry-participant');

                        $app->post('/unentry', EntryController::class . '::unentryFromAdmin')
                            ->setName('admin-unentry-participant');

                        $app->post('/unleave', EntryController::class . '::unleaveFromAdmin')
                            ->setName('admin-unleave-participant');

                        $app->post('/setDealAsDone/{dealSlug}', DealController::class . '::setDealAsDone')
                            ->setName('admin-set-deal-as-done');

                        $app->get('/showDetails', AdminParticipantController::class . '::showParticipantDetails')
                            ->setName('admin-show-participant-details-changeable');

                        $app->post('/changeDetails', AdminParticipantController::class . '::changeParticipantDetails')
                            ->setName('admin-change-participant-details');

                        $app->post('/swapTroopLeader', AdminTroopController::class . '::swapTroopLeader')
                            ->setName('admin-swap-troop-leader');
                    });

                    $app->group('/changeRole/{participantId}', function (RouteCollectorProxy $app) {
                        $app->get('/show', AdminParticipantController::class . '::showRole')
                            ->setName('admin-show-role');

                        $app->post('/change', AdminParticipantController::class . '::changeRole')
                            ->setName('admin-change-role');

                        $app->post('/cancel', AdminParticipantController::class . '::cancel')
                            ->setName('admin-cancel-participant');
                    });

                    $app->get('/showPaid', AdminParticipantController::class . '::showPaid')
                        ->setName('admin-show-stats');

                    $app->get('/showOpen', AdminParticipantController::class . '::showOpen')
                        ->setName('admin-show-open');

                    $app->group('/approving', function (RouteCollectorProxy $app) {
                        $app->get('', AdminParticipantController::class . '::showApproving')
                            ->setName('admin-show-approving');

                        $app->post(
                            '/approveParticipant/{participantId}',
                            AdminParticipantController::class . '::approveParticipant',
                        )
                            ->setName('admin-approve');

                        $app->get(
                            '/denyParticipant/{participantId}',
                            AdminParticipantController::class . '::showDenyParticipant',
                        )
                            ->setName('admin-deny-participant-show');

                        $app->post(
                            '/denyParticipant/{participantId}',
                            AdminParticipantController::class . '::denyParticipant',
                        )
                            ->setName('admin-deny-participant');
                    });

                    $app->group('/payments', function (RouteCollectorProxy $app) {
                        $app->get('', AdminPaymentController::class . '::showPayments')
                            ->setName('admin-show-payments');

                        $app->get('/cancelPayment/{paymentId}', AdminPaymentController::class . '::showCancelPayment')
                            ->setName('admin-cancel-payment-show');

                        $app->post('/cancelPayment/{paymentId}', AdminPaymentController::class . '::cancelPayment')
                            ->setName('admin-cancel-payment');

                        $app->get(
                            '/returnToApproval/{participantId}',
                            AdminPaymentController::class . '::showReturnToApproval',
                        )
                            ->setName('admin-return-to-approval-show');

                        $app->post(
                            '/returnToApproval/{participantId}',
                            AdminPaymentController::class . '::returnToApproval',
                        )
                            ->setName('admin-return-to-approval');

                        $app->get(
                            '/changePrice/{paymentId}',
                            AdminPaymentController::class . '::showChangePaymentPrice',
                        )
                            ->setName('admin-show-change-payment-price');

                        $app->post('/changePrice/{paymentId}', AdminPaymentController::class . '::changePaymentPrice')
                            ->setName('admin-change-payment-price');

                        $app->post('/cancelDuePayments', AdminPaymentController::class . '::cancelAllDuePayments')
                            ->setName('admin-cancel-due-payments');

                        $app->post('/confirmPayment/{paymentId}', AdminPaymentController::class . '::confirmPayment')
                            ->setName('admin-confirm-payment');

                        $app->group('/auto', function (RouteCollectorProxy $app) {
                            $app->get('', AdminPaymentController::class . '::showAutoPayments')
                                ->setName('admin-show-auto-payments');

                            $app->post('/updatePayments', AdminPaymentController::class . '::updatePayments')
                                ->setName('admin-update-payments');

                            $app->post(
                                '/setPaymentPaired/{bankPaymentId}',
                                AdminPaymentController::class . '::markBankPaymentPaired',
                            )->setName('admin-set-payment-paired');

                            $app->post(
                                '/setPaymentUnrelated/{bankPaymentId}',
                                AdminPaymentController::class . '::markBankPaymentUnrelated',
                            )->setName('admin-set-payment-unrelated');
                        });

                        $app->get('/showTransferPayment', AdminPaymentController::class . '::showTransferPayment')
                            ->setName('admin-show-transfer-payment');

                        $app->post('/transferPayment', AdminPaymentController::class . '::transferPayment')
                            ->setName('admin-transfer-payment');

                        $app->get(
                            '/addNewPayment/{participantId}',
                            AdminPaymentController::class . '::showAddNewPayment',
                        )
                            ->setName('admin-show-add-new-payment');

                        $app->post('/addNewPayment/{participantId}', AdminPaymentController::class . '::addNewPayment')
                            ->setName('admin-add-new-payment');

                        $app->post('/generateMorePayments', AdminPaymentController::class . '::generateMorePayments')
                            ->setName('admin-generate-more-payments');
                    });

                    $app->group('/orders', function (RouteCollectorProxy $app) {
                        $app->get('', OrderAdminController::class . '::showOrders')
                            ->setName('admin-orders');

                        $app->post('/{orderId}/refunded', OrderAdminController::class . '::markRefunded')
                            ->setName('admin-order-refunded');
                    })->add(PaidProgrammesAllowedOnlyMiddleware::class);

                    $app->group('/troopManagement', function (RouteCollectorProxy $app) {
                        $app->get('', AdminTroopController::class . '::showTroopManagement')
                            ->setName('admin-troop-management');

                        $app->post('/tieTogether', AdminTroopController::class . '::tieTogether')
                            ->setName('admin-troop-tie-together');

                        $app->post('/untie', AdminTroopController::class . '::untie')
                            ->setName('admin-troop-untie');
                    });

                    $app->group('/subcampAssignment', function (RouteCollectorProxy $app) {
                        $app->get('', AdminParticipantController::class . '::showSubcampAssignment')
                            ->setName('admin-subcamp-assignment');

                        $app->post('', AdminParticipantController::class . '::assignSubcamps')
                            ->setName('admin-subcamp-assignment-run');
                    })->add(SubcampAssignmentAllowedOnlyMiddleware::class);

                    $app->group('/foodStats', function (RouteCollectorProxy $app) {
                        $app->get('', AdminEventController::class . '::showDetailedFoodStats')
                             ->setName('admin-food-stats');
                    })->add(ShowFoodStatsAllowedOnly::class);

                    $app->get('/finances', AdminEventController::class . '::showFinances')
                        ->setName('admin-finances');

                    $app->group('/export', function (RouteCollectorProxy $app) {
                        $app->get('/health', ExportController::class . '::exportHealthData')
                            ->setName('admin-export-health');

                        $app->get('/paid', ExportController::class . '::exportPaidData')
                            ->setName('admin-export-paid');

                        $app->get('/full', ExportController::class . '::exportFullData')
                            ->setName('admin-export-full');

                        $app->get('/patrolsRoster', ExportController::class . '::exportPatrolsRoster')
                            ->setName('admin-export-patrols-roster');

                        $app->group('/badges', function (RouteCollectorProxy $app) {
                            $app->get('', ExportController::class . '::showBadgesForm')
                                ->setName('admin-badges-form');

                            $app->get('/generate-full', ExportController::class . '::exportBadges')
                                ->setName('admin-export-full-badges');

                            $app->get('/generate-blank', ExportController::class . '::exportBlankBadges')
                                ->setName('admin-export-blank-badges');
                        })->add(BadgesAllowedOnlyMiddleware::class);

                        $app->get('/subcampAssignment', ExportController::class . '::exportSubcampAssignment')
                            ->setName('admin-export-subcamp-assignment')
                            ->add(SubcampAssignmentAllowedOnlyMiddleware::class);

                        $app->group('/food', function (RouteCollectorProxy $app) {
                            $app->get('/summary', ExportController::class . '::exportFoodSummary')
                                ->setName('admin-export-food');
                            // also used for troops
                            $app->get('/patrols', ExportController::class . '::exportFoodPatrolsAndTroops')
                                ->setName('admin-export-patrols-food');
                        });
                    });

                    $app->group('/organizing-team', function (RouteCollectorProxy $app) {
                        $app->get('', AdminEventController::class . '::showOrganizingTeam')
                            ->setName('admin-organizing-team');

                        $app->post('/regenerateToken', AdminEventController::class . '::regenerateOrganizingTeamToken')
                            ->setName('admin-organizing-team-regenerate-token');
                    });

                    $app->group('/technical-teams', function (RouteCollectorProxy $app) {
                        $app->get('', AdminEventController::class . '::showTechnicalTeams')
                            ->setName('admin-technical-teams');

                        $app->post('/regenerateToken', AdminEventController::class . '::regenerateTechnicalTeamToken')
                            ->setName('admin-technical-teams-regenerate-token');
                    });

                    $app->get('/roleManagement', AdminEventController::class . '::showRoleManagement')
                        ->setName('admin-role-management');

                    $app->post('/roleManagement', AdminEventController::class . '::saveRoleManagement')
                        ->setName('admin-save-role-management');
                })->add(AdminsOnlyMiddleware::class)->add(LoggedOnlyMiddleware::class);

                $app->group('/admin/export', function (RouteCollectorProxy $app) {
                    $app->get('/programmes', ExportController::class . '::exportProgrammes')
                        ->setName('admin-export-programmes');

                    $app->get('/programmes-list', ExportController::class . '::exportProgrammesList')
                        ->setName('admin-export-programmes-list');

                    $app->get('/programmes-print', ExportController::class . '::exportProgrammesPrint')
                        ->setName('admin-export-programmes-print');
                })->add(ProgrammeAdminsOnlyMiddleware::class)->add(LoggedOnlyMiddleware::class);

                $app->group('/admin/programmes', function (RouteCollectorProxy $app) {
                    $app->get('', ProgrammeAdminController::class . '::overview')
                        ->setName('admin-programmes');

                    $app->post('/window', ProgrammeAdminController::class . '::saveWindow')
                        ->setName('admin-programme-window');

                    $app->post('/pairings/purge', ProgrammeAdminController::class . '::purgePendingPairings')
                        ->setName('admin-programme-pairings-purge');

                    $app->get('/sections', ProgrammeSectionAdminController::class . '::overview')
                        ->setName('admin-programme-sections');

                    $app->post('/sections', ProgrammeSectionAdminController::class . '::create')
                        ->setName('admin-programme-section-create');

                    $app->post('/sections/{sectionId}/edit', ProgrammeSectionAdminController::class . '::update')
                        ->setName('admin-programme-section-update');

                    $app->post('/sections/{sectionId}/delete', ProgrammeSectionAdminController::class . '::delete')
                        ->setName('admin-programme-section-delete');

                    $app->post(
                        '/sections/{sectionId}/move/{direction:up|down}',
                        ProgrammeSectionAdminController::class . '::move',
                    )->setName('admin-programme-section-move');

                    $app->get('/places', ProgrammePlaceAdminController::class . '::overview')
                        ->setName('admin-programme-places');

                    $app->post('/places', ProgrammePlaceAdminController::class . '::create')
                        ->setName('admin-programme-place-create');

                    $app->post('/places/{placeId}/edit', ProgrammePlaceAdminController::class . '::update')
                        ->setName('admin-programme-place-update');

                    $app->post('/places/{placeId}/delete', ProgrammePlaceAdminController::class . '::delete')
                        ->setName('admin-programme-place-delete');

                    $app->get('/new', ProgrammeAdminController::class . '::showCreate')
                        ->setName('admin-programme-new');

                    $app->post('/new', ProgrammeAdminController::class . '::create')
                        ->setName('admin-programme-create');

                    $app->get('/import', ProgrammeAdminController::class . '::showImport')
                        ->setName('admin-programme-import');

                    $app->post('/import', ProgrammeAdminController::class . '::import')
                        ->setName('admin-programme-import-run');

                    $app->get('/{programmeId}/edit', ProgrammeAdminController::class . '::showEdit')
                        ->setName('admin-programme-edit');

                    $app->post('/{programmeId}/edit', ProgrammeAdminController::class . '::update')
                        ->setName('admin-programme-update');

                    $app->post('/{programmeId}/delete', ProgrammeAdminController::class . '::delete')
                        ->setName('admin-programme-delete');

                    $app->get('/{programmeId}', ProgrammeAdminController::class . '::detail')
                        ->setName('admin-programme-detail');

                    $app->post('/{programmeId}/assign', ProgrammeAdminController::class . '::assign')
                        ->setName('admin-programme-assign');

                    $app->post('/{programmeId}/remove/{participantId}', ProgrammeAdminController::class . '::remove')
                        ->setName('admin-programme-remove');

                    $app->get('/{programmeId}/print', ExportController::class . '::printProgramme')
                        ->setName('admin-programme-print');

                    $app->get('/{programmeId}/image', ProgrammeImageAdminController::class . '::full')
                        ->setName('admin-programme-image');

                    $app->post(
                        '/{programmeId}/images/{imageId}/edit',
                        ProgrammeImageAdminController::class . '::update',
                    )->setName('admin-programme-image-update');

                    $app->post(
                        '/{programmeId}/images/{imageId}/move/{direction:up|down}',
                        ProgrammeImageAdminController::class . '::move',
                    )->setName('admin-programme-image-move');

                    $app->post(
                        '/{programmeId}/images/{imageId}/delete',
                        ProgrammeImageAdminController::class . '::delete',
                    )->setName('admin-programme-image-delete');

                    $app->get(
                        '/{programmeId}/images/{imageId}/thumb',
                        ProgrammeImageAdminController::class . '::thumb',
                    )->setName('admin-programme-image-thumb');
                })->add(ProgrammeAdminsOnlyMiddleware::class)->add(LoggedOnlyMiddleware::class);
            })->add(EventRequiredMiddleware::class);
        })->add(RequestTooLargeMiddleware::class)
            ->add(CrossSiteRequestMiddleware::class)
            ->add(WebRefusalMiddleware::class)
            ->add(FailedEmailWarningMiddleware::class);

        $app->group($app->getBasePath() . '/v3', function (RouteCollectorProxy $app) {
            $app->group('/kissj', function (RouteCollectorProxy $app) {
                $app->get('/health', HealthController::class . '::check')
                    ->setName('health');
            });

            $app->group('/entry', function (RouteCollectorProxy $app) {
                $app->get('/list', EntryController::class . '::list')
                    ->add(ApiClientMiddleware::class)
                    ->setName('entry-list');

                $app->map(['POST', 'OPTIONS'], '/code/{entryCode}', EntryController::class . '::entry')
                    ->add(ApiClientMiddleware::class)
                    ->add(AddCorsHeaderForAppDomainsMiddleware::class)
                    ->setName('entry');

                $app->map(
                    ['POST', 'OPTIONS'],
                    '/participant/{participantId}',
                    EntryController::class . '::entryParticipantFromWebApp',
                )
                    ->add(ApiClientMiddleware::class)
                    ->add(AddCorsHeaderForAppDomainsMiddleware::class)
                    ->setName('entry-participant-from-web-app');

                $app->map(
                    ['POST', 'OPTIONS'],
                    '/group/{participantId}',
                    EntryController::class . '::entryGroupFromWebApp',
                )
                    ->add(ApiClientMiddleware::class)
                    ->add(AddCorsHeaderForAppDomainsMiddleware::class)
                    ->setName('entry-group-from-web-app');
            });

            $app->group('/leave', function (RouteCollectorProxy $app) {
                $app->map(
                    ['POST', 'OPTIONS'],
                    '/participant/{participantId}',
                    EntryController::class . '::leaveParticipantFromWebApp',
                )
                    ->setName('leave-participant-from-web-app');

                $app->map(
                    ['POST', 'OPTIONS'],
                    '/group/{participantId}',
                    EntryController::class . '::leaveGroupFromWebApp',
                )
                    ->setName('leave-group-from-web-app');
            })->add(ApiClientMiddleware::class)->add(AddCorsHeaderForAppDomainsMiddleware::class);

            $app->group('/vendor', function (RouteCollectorProxy $app) {
                $app->map(['POST', 'OPTIONS'], '/bearercheck', ParticipantVendorController::class . '::bearerCheck')
                    ->setName('vendor-bearer-check');

                $app->map(
                    ['GET', 'OPTIONS'],
                    '/participant/{tieCode}',
                    ParticipantVendorController::class . '::retrieveParticipantByTieCode',
                )
                    ->setName('vendor-participant-by-tie-code');
            })->add(ApiClientMiddleware::class)->add(AddCorsHeaderForAppDomainsMiddleware::class);

            $app->group('/programme', function (RouteCollectorProxy $app) {
                $app->get('/list', ProgrammeApiController::class . '::list')
                    ->setName('programme-api-list');

                $app->get('/occupancy', ProgrammeApiController::class . '::occupancy')
                    ->setName('programme-api-occupancy');

                $app->get('/enrolments', ProgrammeApiController::class . '::enrolments')
                    ->setName('programme-api-enrolments');

                $app->get(
                    '/{programmeId:[0-9]+}/participants',
                    ProgrammeApiController::class . '::programmeParticipants',
                )
                    ->setName('programme-api-programme-participants');

                $app->get('/participant/session', ProgrammeApiController::class . '::participantBySession')
                    ->setName('programme-api-participant-by-session')
                    ->add(DeviceSessionMiddleware::class);

                $app->post('/{programmeId:[0-9]+}/enrol', ProgrammeApiController::class . '::enrol')
                    ->setName('programme-api-enrol')
                    ->add(DeviceSessionMiddleware::class);

                $app->post('/{programmeId:[0-9]+}/withdraw', ProgrammeApiController::class . '::withdraw')
                    ->setName('programme-api-withdraw')
                    ->add(DeviceSessionMiddleware::class);

                $app->post('/{programmeId:[0-9]+}/swap', ProgrammeApiController::class . '::swap')
                    ->setName('programme-api-swap')
                    ->add(DeviceSessionMiddleware::class);
            })->add(ApiClientMiddleware::class);

            $app->group('/participant', function (RouteCollectorProxy $app) {
                $app->get('/roles', ParticipantApiController::class . '::roles')
                    ->setName('participant-api-roles');

                $app->get('/subcamps', ParticipantApiController::class . '::subcamps')
                    ->setName('participant-api-subcamps');

                $app->get('/deals', ParticipantApiController::class . '::deals')
                    ->setName('participant-api-deals');
            })->add(ApiClientMiddleware::class);

            $app->group('/device', function (RouteCollectorProxy $app) {
                $app->post('/pairing/start', DeviceApiController::class . '::pairingStart')
                    ->setName('device-api-pairing-start');

                $app->post('/pairing/poll', DeviceApiController::class . '::pairingPoll')
                    ->setName('device-api-pairing-poll');

                $app->post('/login/exchange', DeviceApiController::class . '::loginExchange')
                    ->setName('device-api-login-exchange');

                $app->post('/session/revoke', DeviceApiController::class . '::revokeSession')
                    ->setName('device-api-session-revoke')
                    ->add(DeviceSessionMiddleware::class);
            })->add(ApiClientMiddleware::class);

            // public: the random filename is the capability, see SessionStartPolicy for the session bypass
            $app->get('/programme/image/{filename:[a-f0-9]{32}}', ProgrammeImageController::class . '::full')
                ->setName('programme-api-image');

            $app->get('/programme/image/{filename:[a-f0-9]{32}}/thumb', ProgrammeImageController::class . '::thumb')
                ->setName('programme-api-image-thumb');

            // public: the token of the deal is the capability, see SessionStartPolicy for the session bypass
            $app->group('/deal', function (RouteCollectorProxy $app) {
                $app->map(['GET', 'OPTIONS'], '/{token}', DealApiController::class . '::read')
                    ->setName('deal-api-read');

                $app->map(['POST', 'OPTIONS'], '/{token}/completion', DealApiController::class . '::complete')
                    ->setName('deal-api-complete');
            })->add(ApiRefusalMiddleware::class)->add(OpenCorsMiddleware::class);

            $app->group('/event/{eventSlug}', function (RouteCollectorProxy $app) {
                $app->get('/stats', EventController::class . '::stats')
                    ->setName('event-stats-api');

                $app->group('/admin', function (RouteCollectorProxy $app) {
                    $app->group('/{participantId}', function (RouteCollectorProxy $app) {
                        $app->post('/adminNote', AdminJsonController::class . '::changeAdminNote')
                            ->setName('admin-change-note');
                    });

                    $app->group('/approving', function (RouteCollectorProxy $app) {
                        $app->post(
                            '/approveParticipant/{participantId}',
                            AdminJsonController::class . '::approveParticipant',
                        )
                            ->setName('admin-approve-json');
                    });

                    $app->group('/payments', function (RouteCollectorProxy $app) {
                        $app->post('/confirmPayment/{paymentId}', AdminJsonController::class . '::confirmPayment')
                            ->setName('admin-confirm-payment-json');
                    });
                })->add(AdminsOnlyMiddleware::class)
                    ->add(LoggedOnlyMiddleware::class)
                    ->add(CrossSiteRequestMiddleware::class);
            })->add(ApiEventRequiredMiddleware::class);
        })->add(ApiRefusalMiddleware::class);

        $app->get($app->getBasePath() . '/{eventSlug}', EventController::class . '::landingPrettyUrl')
            ->setName('landingPrettyUrl');

        return $app;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getBasePathSlashPrefixed(App $app): string
    {
        $basePath = $app->getBasePath();
        if ($basePath === '') {
            return '/';
        }

        return $basePath;
    }
}
