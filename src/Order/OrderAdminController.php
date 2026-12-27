<?php

declare(strict_types=1);

namespace kissj\Order;

use kissj\AbstractController;
use kissj\Event\Event;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class OrderAdminController extends AbstractController
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly ParticipantOrderRepository $participantOrderRepository,
    ) {
    }

    public function showOrders(Request $request, Response $response, Event $event): Response
    {
        $orders = $this->participantOrderRepository->findForEvent($event);
        $selectedStatus = $this->findStatusInQuery($request);

        return $this->view->render($response, 'admin/orders-admin.twig', [
            'orders' => $selectedStatus === null ? $orders : $this->filterByStatus($orders, $selectedStatus),
            'totalCount' => count($orders),
            'statuses' => OrderStatus::cases(),
            'statusCounts' => $this->countByStatus($orders),
            'selectedStatus' => $selectedStatus,
        ]);
    }

    public function markRefunded(Request $request, Response $response, Event $event, int $orderId): Response
    {
        $this->orderService->markRefunded($this->participantOrderRepository->getById($orderId, $event));
        $this->flashMessages->success('flash.success.orderRefunded');

        return $this->redirect(
            $request,
            $response,
            'admin-orders',
            queryParams: ['status' => OrderStatus::ToRefund->value],
        );
    }

    private function findStatusInQuery(Request $request): ?OrderStatus
    {
        $status = $request->getQueryParams()['status'] ?? null;

        return is_string($status) ? OrderStatus::tryFrom($status) : null;
    }

    /**
     * @param list<ParticipantOrder> $orders
     * @return list<ParticipantOrder>
     */
    private function filterByStatus(array $orders, OrderStatus $status): array
    {
        return array_values(array_filter(
            $orders,
            static fn (ParticipantOrder $order): bool => $order->getStatus() === $status,
        ));
    }

    /**
     * @param list<ParticipantOrder> $orders
     * @return array<string, int> status => number of orders, a status without orders is left out
     */
    private function countByStatus(array $orders): array
    {
        return array_count_values(array_map(
            static fn (ParticipantOrder $order): string => $order->getStatus()->value,
            $orders,
        ));
    }
}
