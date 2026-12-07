<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\CompletedOrderDetails;
use App\Models\Order;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CompletedOrderGpCommunicationTest extends TestCase
{
    #[TestWith(['new', null])]
    #[TestWith(['new', 123])]
    #[TestWith(['reorder', 123])]
    public function test_gp_communication_is_available_without_a_saved_gp_address(string $type, ?int $sessionId): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $page = new class extends CompletedOrderDetails
        {
            public function gpCommunicationFor(Order $order): ActionGroup
            {
                $this->record = $order;

                return collect($this->getHeaderActions())->first(
                    fn ($action) => $action instanceof ActionGroup && $action->getLabel() === 'GP Communication',
                );
            }
        };
        $order = new Order(['meta' => ['type' => $type, 'consultation_session_id' => $sessionId]]);
        $order->setRelation('user', null);

        $group = $page->gpCommunicationFor($order);
        $this->assertFalse($group->isHidden());

        $actions = collect($group->getActions())->keyBy(fn ($action) => $action->getName());
        $this->assertFalse($actions['assign_gp_email']->isHiddenInGroup());
        $this->assertStringEndsWith('/admin/gp-directory', $actions['open_gp_directory']->getUrl());
        $this->assertSame($sessionId === null, $actions['email_gp_notification']->isHiddenInGroup());
    }
}
