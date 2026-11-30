<?php

namespace App\Filament\Resources\PendingOrders;

use Carbon\Carbon;
use Throwable;
use Illuminate\Support\Collection;
use Filament\Tables\Filters\SelectFilter;
use App\Filament\Resources\PendingOrders\Pages\CreatePendingOrder;
use App\Filament\Resources\PendingOrders\Pages\EditPendingOrder;
use App\Filament\Resources\PendingOrders\Pages\ListPendingOrders;             // Forms components
use App\Filament\Resources\PendingOrders\Schemas\PendingOrderForm;
use App\Filament\Resources\PendingOrders\Tables\PendingOrdersTable;
use Filament\Actions\Action;
use App\Models\PendingOrder;
use App\Models\PatientEmailTemplate;
use App\Models\Appointment;
use App\Models\Order;
use App\Models\User;
use App\Support\DatabaseSchema as DBSchema;
use App\Support\AdminNavigationCounts;
use App\Support\AdminNoteFormatter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use BackedEnum;
use UnitEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema as FilamentSchema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Filament\Tables;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\HtmlString;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Grid;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Http;
use App\Mail\OrderApprovedMail;
use Illuminate\Support\Str;
use Illuminate\Support\Arr;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Notifications\Notification;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Facades\Filament;


class PendingOrderResource extends Resource
{
    protected static ?string $model = PendingOrder::class;

    /**
     * Avoid resolving the same review banner twice while Filament builds one
     * order modal (description + footer action visibility).
     *
     * WeakMap keeps the cache tied to the in-memory model instance only, so it
     * cannot leak into the database or keep records alive between requests.
     */
    protected static ?\WeakMap $sixMonthReviewBannerCache = null;

    protected static function ryftPaymentSessionForPending(PendingOrder $record): string
    {
        $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);

        $sessionId = trim((string) (
            data_get($meta, 'payment_session_id')
            ?? data_get($meta, 'ryft.payment_session_id')
            ?? data_get($meta, 'ryft_payment_session_id')
            ?? data_get($meta, 'last_payment.paymentSessionId')
            ?? ''
        ));

        if ($sessionId !== '') {
            return $sessionId;
        }

        $order = Order::query()->where('reference', $record->reference)->first();
        $orderMeta = is_array($order?->meta ?? null)
            ? $order->meta
            : (json_decode($order?->meta ?? '[]', true) ?: []);

        return trim((string) (
            data_get($orderMeta, 'payment_session_id')
            ?? data_get($orderMeta, 'ryft.payment_session_id')
            ?? data_get($orderMeta, 'ryft_payment_session_id')
            ?? data_get($orderMeta, 'last_payment.paymentSessionId')
            ?? ''
        ));
    }

    protected static function isPaidRyftPending(PendingOrder $record): bool
    {
        return strtolower(trim((string) $record->payment_status)) === 'paid'
            && static::ryftPaymentSessionForPending($record) !== '';
    }

    /** @return array{status: string, refund_id: string} */
    protected static function refundRyftPayment(PendingOrder $record, string $reason): array
    {
        $paymentSessionId = static::ryftPaymentSessionForPending($record);
        $secret = trim((string) config('services.ryft.secret'));
        $base = rtrim((string) config('services.ryft.base'), '/');

        // Keep the admin refund endpoint in the same Ryft environment as the
        // payment API. Sandbox keys cannot authenticate against the live API.
        if (str_contains(strtolower($secret), 'sandbox')
            && ! str_contains(strtolower($base), 'sandbox')) {
            $base = 'https://sandbox-api.ryftpay.com';
        }

        if ($paymentSessionId === '') {
            throw new \RuntimeException('No Ryft payment session was found for this order.');
        }
        if ($secret === '') {
            throw new \RuntimeException('Ryft refund is not configured. Add RYFT_SECRET to the admin application environment.');
        }

        $response = Http::withHeaders([
                'Authorization' => $secret,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->timeout(20)
            ->post($base . '/v1/payment-sessions/' . rawurlencode($paymentSessionId) . '/refunds', [
                'reason' => $reason !== '' ? $reason : 'Order rejected by Pharmacy Express',
            ]);

        $payload = $response->json();
        if (! $response->successful()) {
            \Log::warning('pending_order.ryft_refund_failed', [
                'reference' => $record->reference,
                'payment_session_id' => $paymentSessionId,
                'http_status' => $response->status(),
                'response' => is_array($payload) ? $payload : null,
            ]);
            throw new \RuntimeException('Ryft could not accept the refund request.');
        }

        return [
            'status' => strtolower(trim((string) data_get($payload, 'status', 'pending'))),
            'refund_id' => trim((string) (data_get($payload, 'id') ?? '')),
        ];
    }

    protected static function rejectAfterRefund(PendingOrder $record, string $note, array $refund): void
    {
        $timestamp = now()->format('d-m-Y H:i');
        $noteLine = $timestamp . ': ' . ($note !== '' ? $note : 'Rejected');
        $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
        $notes = preg_split("/\r\n|\n|\r/", (string) data_get($meta, 'rejection_notes', ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (! in_array($noteLine, $notes, true)) {
            $notes[] = $noteLine;
        }

        data_set($meta, 'rejection_notes', implode("\n", $notes));
        data_set($meta, 'rejected_at', now()->toISOString());
        data_set($meta, 'ryft.refund_id', $refund['refund_id']);
        data_set($meta, 'ryft.refund_status', $refund['status']);
        data_set($meta, 'ryft.refund_requested_at', now()->toISOString());
        $paymentStatus = $refund['status'] === 'succeeded' ? 'refunded' : 'refund_pending';

        $record->forceFill([
            'status' => 'rejected',
            'booking_status' => 'rejected',
            'payment_status' => $paymentStatus,
            'meta' => $meta,
        ])->save();

        $order = Order::query()->where('reference', $record->reference)->first();
        if ($order) {
            $orderMeta = is_array($order->meta) ? $order->meta : (json_decode($order->meta ?? '[]', true) ?: []);
            data_set($orderMeta, 'rejection_notes', implode("\n", $notes));
            data_set($orderMeta, 'rejected_at', now()->toISOString());
            data_set($orderMeta, 'ryft.refund_id', $refund['refund_id']);
            data_set($orderMeta, 'ryft.refund_status', $refund['status']);
            data_set($orderMeta, 'ryft.refund_requested_at', now()->toISOString());
            $order->forceFill([
                'status' => 'rejected',
                'booking_status' => 'rejected',
                'payment_status' => $paymentStatus,
                'meta' => $orderMeta,
            ])->save();
        }

        if (DBSchema::hasColumn('appointments', 'status')
            && DBSchema::hasColumn('appointments', 'order_reference')
            && $record->reference) {
            DB::table('appointments')
                ->where('order_reference', $record->reference)
                ->update(['status' => 'rejected', 'updated_at' => now()]);
        }
    }

    protected static function normEmail($v): string
    {
        return strtolower(trim((string) ($v ?? '')));
    }

    protected static function patientEmailForPending($record): ?string
    {
        if (! $record) {
            return null;
        }

        $meta = is_array($record->meta)
            ? $record->meta
            : (json_decode($record->meta ?? '[]', true) ?: []);

        foreach ([
            $record->email ?? null,
            data_get($meta, 'email'),
            data_get($meta, 'patient.email'),
            data_get($meta, 'patient_snapshot.email'),
            data_get($meta, 'customer.email'),
            data_get($meta, 'contact.email'),
            optional($record->user)->email,
        ] as $candidate) {
            $email = trim((string) ($candidate ?? ''));

            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $email;
            }
        }

        return null;
    }

    protected static function patientEmailAdminNote(
        string $email,
        string $subject,
        string $body,
        ?string $administrator = null,
        ?Carbon $sentAt = null,
    ): string {
        $sentAt ??= now();
        $administrator = trim((string) $administrator);

        $header = $sentAt->format('d-m-Y H:i').': Email sent to '.$email;
        if ($administrator !== '') {
            $header .= ' by '.$administrator;
        }

        return $header."\nSubject: ".$subject."\nMessage:\n".$body;
    }

    protected static function appendPatientEmailToAdminNotes(
        PendingOrder $record,
        string $email,
        string $subject,
        string $body,
    ): void {
        $meta = is_array($record->meta)
            ? $record->meta
            : (json_decode($record->meta ?? '[]', true) ?: []);

        $existing = data_get($meta, 'admin_notes', '');
        if (is_array($existing)) {
            $existing = collect($existing)
                ->map(fn ($note) => is_scalar($note) ? (string) $note : json_encode($note, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                ->filter(fn ($note) => filled($note))
                ->implode("\n");
        }

        $administrator = auth()->user();
        $administratorLabel = AdminNoteFormatter::authorName($administrator);
        $note = static::patientEmailAdminNote($email, $subject, $body, $administratorLabel);

        data_set($meta, 'admin_notes', filled($existing) ? rtrim((string) $existing)."\n\n".$note : $note);
        $record->meta = $meta;
        $record->save();
    }

    protected static function renderPatientEmailTemplate(string $text, $record): string
    {
        $meta = is_array($record?->meta)
            ? $record->meta
            : (json_decode($record?->meta ?? '[]', true) ?: []);

        $patientName = trim((string) (
            data_get($meta, 'firstName')
            ?: data_get($meta, 'first_name')
            ?: data_get($meta, 'patient.firstName')
            ?: data_get($meta, 'patient.first_name')
            ?: optional($record?->user)->first_name
            ?: 'Patient'
        ));
        $serviceName = trim((string) (
            data_get($meta, 'service_name')
            ?: data_get($meta, 'serviceName')
            ?: data_get($meta, 'service')
            ?: $record?->service_name
            ?: 'Pharmacy Express'
        ));
        $bookingBase = rtrim((string) (config('app.frontend_url') ?: 'https://pharmacy-express.co.uk'), '/');

        return strtr($text, [
            '{{patient_name}}' => $patientName !== '' ? $patientName : 'Patient',
            '{{reference}}' => trim((string) ($record?->reference ?? '')),
            '{{service_name}}' => $serviceName !== '' ? $serviceName : 'Pharmacy Express',
            '{{pharmacy_name}}' => config('mail.from.name') ?: 'Pharmacy Express',
            '{{booking_link}}' => $bookingBase . '/appointment/book',
        ]);
    }

    protected static function normPhone($v): string
    {
        $digits = preg_replace('/\D+/', '', (string) ($v ?? ''));
        return is_string($digits) ? $digits : '';
    }

    protected static function normName($v): string
    {
        return strtolower(trim((string) ($v ?? '')));
    }

    protected static function normPostcode($v): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim((string) ($v ?? ''))));
    }

    protected static function isWeightManagementRecord($record): bool
    {
        if (! $record) {
            return false;
        }

        $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
        $ref = strtoupper((string) ($record->reference ?? ''));
        $slug = strtolower(trim((string) (data_get($meta, 'service_slug') ?? '')));

        return $slug === 'weight-management'
            || str_starts_with($ref, 'PWMN')
            || str_starts_with($ref, 'PWMR');
    }

    protected static function isWeightManagementReorder(?PendingOrder $record): bool
    {
        if (! static::isWeightManagementRecord($record)) {
            return false;
        }

        $meta = $record->meta;
        $type = strtolower(trim((string) (data_get($meta, 'type') ?? data_get($meta, 'mode') ?? data_get($meta, 'flow'))));
        $path = strtolower((string) (data_get($meta, 'path') ?? data_get($meta, 'source_url') ?? data_get($meta, 'referer')));
        $reference = strtoupper((string) $record->reference);

        return in_array($type, ['reorder', 'repeat', 're-order', 'repeat-order'], true)
            || str_contains($path, '/reorder')
            || preg_match('/^(?:PWMR|PTC[A-Z]*R)[0-9]+$/', $reference) === 1;
    }

    protected static function recordRepeatScrVerification(PendingOrder $record): void
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User && $user->is_staff, 403);

        DB::transaction(function () use ($record, $user): void {
            $order = static::getEloquentQuery()->lockForUpdate()->find($record->getKey());
            abort_unless(static::isWeightManagementReorder($order), 404);

            DB::table('repeat_scr_verifications')->insert([
                'order_id' => $order->getKey(),
                'pharmacist_user_id' => $user->getKey(),
                'pharmacist_name' => $user->pharmacist_display_name ?: ($user->name ?: ($user->full_name ?: 'Staff user #' . $user->getKey())),
                'verified_at' => now('UTC')->toDateTimeString(),
            ]);
        });

        Notification::make()->success()->title('Repeat SCR check recorded')->send();
    }

    protected static function repeatScrVerificationSection(): Section
    {
        return Section::make('Repeat SCR verification')
            ->columnSpanFull()
            ->visible(fn ($record): bool => static::isWeightManagementReorder($record))
            ->schema([
                TextEntry::make('repeat_scr_verification_history')
                    ->hiddenLabel()
                    ->placeholder('No repeat SCR check recorded.')
                    ->listWithLineBreaks()
                    ->state(fn (PendingOrder $record): array => DB::table('repeat_scr_verifications')
                        ->where('order_id', $record->getKey())
                        ->orderByDesc('id')
                        ->get(['verified_at', 'pharmacist_name'])
                        ->map(function ($check): string {
                            $localTime = Carbon::parse($check->verified_at, 'UTC')->setTimezone('Europe/London');
                            $dateTime = $localTime->format($localTime->isDST() ? 'd M Y, H:i T' : 'd M Y, H:i');

                            return 'SCR done · ' . $dateTime . ' · ' . $check->pharmacist_name;
                        })
                        ->all()),
            ]);
    }

    protected static function sixMonthReviewHistoryForPending($record): string
    {
        if (! $record) {
            return '—';
        }

        $userId = (int) ($record->user_id ?? optional($record->user)->id ?? 0);
        if ($userId < 1) {
            return '—';
        }

        $rows = collect();

        $collectFromRecord = function ($sourceRecord, string $sourceLabel) use (&$rows) {
            if (! $sourceRecord) {
                return;
            }

            $meta = is_array($sourceRecord->meta)
                ? $sourceRecord->meta
                : (json_decode($sourceRecord->meta ?? '[]', true) ?: []);

            $reviews = data_get($meta, 'six_month_reviews', []);
            if (! is_array($reviews)) {
                return;
            }

            foreach ($reviews as $review) {
                if (! is_array($review)) {
                    continue;
                }

                $text = trim((string) ($review['text'] ?? $review['review'] ?? $review['note'] ?? ''));

                $date = $review['date'] ?? $review['created_at'] ?? $sourceRecord->created_at ?? null;

                try {
                    $dateText = $date ? Carbon::parse($date)->format('d-m-Y H:i') : '—';
                } catch (Throwable $e) {
                    $dateText = (string) $date;
                }

                $author = trim((string) ($review['by'] ?? $review['author'] ?? ''));
                $reference = (string) ($sourceRecord->reference ?? '');

                $formatNumber = function ($value, int $decimals = 1): string {
                    if ($value === null || $value === '') {
                        return '';
                    }

                    $formatted = number_format((float) $value, $decimals, '.', '');

                    return str_contains($formatted, '.')
                        ? rtrim(rtrim($formatted, '0'), '.')
                        : $formatted;
                };

                $heightUnit = strtolower(trim((string) ($review['height_unit'] ?? '')));
                $weightUnit = strtolower(trim((string) ($review['weight_unit'] ?? '')));

                $heightText = '';
                if ($heightUnit === 'imperial') {
                    $heightParts = [];
                    if (($review['height_ft'] ?? null) !== null && $review['height_ft'] !== '') {
                        $heightParts[] = $formatNumber($review['height_ft']) . ' ft';
                    }
                    if (($review['height_in'] ?? null) !== null && $review['height_in'] !== '') {
                        $heightParts[] = $formatNumber($review['height_in']) . ' in';
                    }
                    $heightText = trim(implode(' ', $heightParts));
                } elseif (($review['height_cm'] ?? null) !== null && $review['height_cm'] !== '') {
                    $heightText = $formatNumber($review['height_cm']) . ' cm';
                } elseif (($review['height'] ?? null) !== null && trim((string) $review['height']) !== '') {
                    $heightText = trim((string) $review['height']);
                }

                $weightText = '';
                if ($weightUnit === 'imperial') {
                    $weightParts = [];
                    if (($review['weight_st'] ?? null) !== null && $review['weight_st'] !== '') {
                        $weightParts[] = $formatNumber($review['weight_st']) . ' st';
                    }
                    if (($review['weight_lb'] ?? null) !== null && $review['weight_lb'] !== '') {
                        $weightParts[] = $formatNumber($review['weight_lb']) . ' lb';
                    }
                    $weightText = trim(implode(' ', $weightParts));
                } elseif (($review['weight_kg'] ?? null) !== null && $review['weight_kg'] !== '') {
                    $weightText = $formatNumber($review['weight_kg']) . ' kg';
                } elseif (($review['weight'] ?? null) !== null && trim((string) $review['weight']) !== '') {
                    $weightText = trim((string) $review['weight']);
                }

                $bmiText = '';
                if (($review['bmi'] ?? null) !== null && $review['bmi'] !== '') {
                    $bmiText = $formatNumber($review['bmi']);
                }

                $measurementParts = [];
                if ($heightText !== '') {
                    $measurementParts[] = 'Height: ' . $heightText;
                }
                if ($weightText !== '') {
                    $measurementParts[] = 'Weight: ' . $weightText;
                }
                if ($bmiText !== '') {
                    $measurementParts[] = 'BMI: ' . $bmiText;
                }

                if ($text === '' && empty($measurementParts)) {
                    continue;
                }

                $rows->push([
                    'sort' => $date ? strtotime((string) $date) : 0,
                    'date' => $dateText,
                    'text' => $text,
                    'measurements' => implode(' | ', $measurementParts),
                    'author' => $author,
                    'reference' => $reference,
                    'source' => $sourceLabel,
                ]);
            }
        };

        try {
            PendingOrder::query()
                ->where('user_id', $userId)
                ->whereNotNull('meta')
                ->latest('id')
                ->limit(50)
                ->get()
                ->each(fn ($pending) => $collectFromRecord($pending, 'Pending'));
        } catch (Throwable $e) {
            //
        }

        try {
            Order::query()
                ->where('user_id', $userId)
                ->whereNotNull('meta')
                ->latest('id')
                ->limit(50)
                ->get()
                ->each(fn ($order) => $collectFromRecord($order, 'Order'));
        } catch (Throwable $e) {
            //
        }

        $rows = $rows
            ->sortByDesc('sort')
            ->unique(fn ($row) => implode('|', [$row['date'], $row['text'], $row['measurements'], $row['reference']]))
            ->values();

        if ($rows->isEmpty()) {
            return '—';
        }

        return $rows->map(function ($row) {
            $parts = ['[' . $row['date'] . ']'];

            if (! empty($row['measurements'])) {
                $parts[] = $row['measurements'];
            }

            if (! empty($row['text'])) {
                $parts[] = $row['text'];
            }

            return implode("\n", $parts);
        })->implode("\n\n");
    }

    protected static function sixMonthReviewBannerForPending($record): ?string
    {
        if (! is_object($record)) {
            return null;
        }

        static::$sixMonthReviewBannerCache ??= new \WeakMap();

        if (isset(static::$sixMonthReviewBannerCache[$record])) {
            return static::$sixMonthReviewBannerCache[$record]['value'];
        }

        $value = static::resolveSixMonthReviewBannerForPending($record);
        static::$sixMonthReviewBannerCache[$record] = ['value' => $value];

        return $value;
    }

    protected static function resolveSixMonthReviewBannerForPending($record): ?string
    {
        if (! $record || ! static::isWeightManagementRecord($record)) {
            return null;
        }

        $userId = (int) ($record->user_id ?? optional($record->user)->id ?? 0);
        if ($userId < 1) {
            return null;
        }

        $wmFilter = function ($query) {
            return $query->where(function ($q) {
                $q->where('reference', 'like', 'PWMN%')
                  ->orWhere('reference', 'like', 'PWMR%')
                  ->orWhereRaw("LOWER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.service_slug')), '')) = ?", ['weight-management']);
            });
        };

        $firstOrder = $wmFilter(Order::query()->where('user_id', $userId))
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if (! $firstOrder || ! $firstOrder->created_at || ! $record->created_at) {
            return null;
        }

        try {
            $firstAt = Carbon::parse($firstOrder->created_at);
            $currentAt = Carbon::parse($record->created_at);
        } catch (\Throwable $e) {
            return null;
        }

        $daysSinceFirst = (int) floor($firstAt->diffInSeconds($currentAt, false) / 86400);
        if ($daysSinceFirst < 180) {
            return null;
        }

        $cycle = (int) floor($daysSinceFirst / 180);
        if ($cycle < 1) {
            return null;
        }

        $dueAt = $firstAt->copy()->addDays($cycle * 180);
        $nextDueAt = $firstAt->copy()->addDays(($cycle + 1) * 180);

        $firstOrderAfterDue = $wmFilter(Order::query()->where('user_id', $userId))
            ->where('created_at', '>=', $dueAt)
            ->where('created_at', '<', $nextDueAt)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if (! $firstOrderAfterDue) {
            return null;
        }

        $currentRef = (string) ($record->reference ?? '');
        $firstRef = (string) ($firstOrderAfterDue->reference ?? '');

        if ($currentRef === '' || $firstRef === '' || $currentRef !== $firstRef) {
            return null;
        }

        return 'This patient is due for their 6-month weight management review.';
    }

    /**
     * Find up to 3 similar users for this pending order (email, phone, name+dob, postcode+lastname, address1+postcode).
     */
    protected static function findSimilarUsersForPending($record): \Illuminate\Support\Collection
    {
        $u = $record->user ?? null;
        if (! $u) return collect();

        $email = static::normEmail($u->email ?? null);
        $phone = static::normPhone($u->phone ?? ($u->phone_number ?? null));
        $first = static::normName($u->first_name ?? null);
        $last  = static::normName($u->last_name ?? null);

        $dob = null;
        if (!empty($u->dob)) {
            try {
                $dob = \Carbon\Carbon::parse($u->dob)->toDateString();
            } catch (\Throwable $e) {
                $dob = null;
            }
        }

        $postcode = static::normPostcode($u->postcode ?? ($u->post_code ?? ($u->postal_code ?? null)));
        $addr1 = static::normName($u->address1 ?? ($u->address_1 ?? ($u->address_line1 ?? null)));

        return \App\Models\User::query()
            ->whereKeyNot($u->getKey())
            ->where(function ($q) use ($email, $phone, $first, $last, $dob, $postcode, $addr1) {
                if ($email !== '') {
                    $q->orWhereRaw('LOWER(email) = ?', [$email]);
                }

                if ($phone !== '') {
                    $q->orWhereRaw("REGEXP_REPLACE(phone, '[^0-9]', '') = ?", [$phone]);
                }

                if ($first !== '' && $last !== '' && $dob) {
                    $q->orWhere(function ($q2) use ($first, $last, $dob) {
                        $q2->whereRaw('LOWER(first_name) = ?', [$first])
                            ->whereRaw('LOWER(last_name) = ?', [$last])
                            ->whereDate('dob', $dob);
                    });
                }

                if ($postcode !== '' && $last !== '') {
                    $q->orWhere(function ($q3) use ($postcode, $last) {
                        $q3->whereRaw('REPLACE(UPPER(postcode), " ", "") = ?', [$postcode])
                            ->whereRaw('LOWER(last_name) = ?', [$last]);
                    });
                }

                if ($addr1 !== '' && $postcode !== '') {
                    $q->orWhere(function ($q4) use ($addr1, $postcode) {
                        $q4->whereRaw('LOWER(address1) = ?', [$addr1])
                            ->whereRaw('REPLACE(UPPER(postcode), " ", "") = ?', [$postcode]);
                    });
                }
            })
            ->limit(3)
            ->get();
    }

    protected static string | \BackedEnum | null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;
    protected static string|UnitEnum|null $navigationGroup = 'Private Services';

    protected static ?string $navigationLabel = 'Pending Approval';
    protected static ?string $pluralLabel = 'Pending Approval';
    protected static ?string $modelLabel = 'Pending Approval';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'reference';

    public static function getEloquentQuery(): Builder
    {
        $q = parent::getEloquentQuery();

        // Prevent one user query per visible table row.
        $q->with('user');

        // Only show records that are still pending.
        // Be defensive because deployments may have slightly different column names.
        try {
            $table = $q->getModel()->getTable();

            if (DBSchema::hasColumn($table, 'status')) {
                $q->whereIn('status', ['pending', 'awaiting', 'waiting']);
            } elseif (DBSchema::hasColumn($table, 'pending_status')) {
                $q->whereIn('pending_status', ['pending', 'awaiting', 'waiting']);
            } elseif (DBSchema::hasColumn($table, 'state')) {
                $q->whereIn('state', ['pending', 'awaiting', 'waiting']);
            }

            // Keep rejected / decided records out of Pending Approval,
            // but do not exclude rows just because approved_at was set earlier.
            // Some orders are later moved back to pending while retaining an approved_at timestamp.
            if (DBSchema::hasColumn($table, 'rejected_at')) {
                $q->whereNull('rejected_at');
            }
            if (DBSchema::hasColumn($table, 'decision_at')) {
                $q->whereNull('decision_at');
            }
        } catch (\Throwable $e) {
            // ignore
        }

        // If this resource is backed directly by the orders table, exclude completed rows directly.
        // Do not use a self-referencing NOT EXISTS query because it can hide every pending row.
        try {
            $table = $q->getModel()->getTable();

            if ($table === 'orders') {
                if (DBSchema::hasColumn($table, 'completed_at')) {
                    $q->whereNull('completed_at');
                }

                if (DBSchema::hasColumn($table, 'status')) {
                    $q->where(function (Builder $statusQuery) {
                        $statusQuery->whereNull('status')
                            ->orWhere('status', '!=', 'completed');
                    });
                }
            }
        } catch (\Throwable $e) {
            // ignore
        }

        // Hide NHS Pharmacy First bookings from Pending Approval.
        // NHS refs are PNHSxxxxxx and we also mark meta.type/service_slug.
        $q = $q->where(function (Builder $w) {
            $w->where(function (Builder $x) {
                // 1) Exclude PNHS references
                $x->whereNull('reference')
                  ->orWhere('reference', 'not like', 'PNHS%');
            })
            // 2) Exclude meta.type == nhs
            ->whereRaw(
                "COALESCE(LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.type'))), '') <> ?",
                ['nhs']
            )
            // 3) Exclude pharmacy-first service slug
            ->whereRaw(
                "COALESCE(LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.service_slug'))), '') <> ?",
                ['pharmacy-first']
            );
        });

        // Only show PAID orders in this resource (unpaid/initiated belong in the Unpaid tab).
        try {
            $table = $q->getModel()->getTable();

            $q->where(function (Builder $w) use ($table) {
                $hasCol = false;
                try {
                    $hasCol = \Illuminate\Support\Facades\Schema::hasColumn($table, 'payment_status');
                } catch (\Throwable $e) {
                    $hasCol = false;
                }

                if ($hasCol) {
                    $w->where('payment_status', 'paid')
                        ->orWhere(function (Builder $legacy) {
                            $legacy->where(function (Builder $missing) {
                                $missing->whereNull('payment_status')
                                    ->orWhere('payment_status', '');
                            })->where(function (Builder $meta) {
                                $meta->whereRaw(
                                    "COALESCE(LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.payment_status'))), '') = ?",
                                    ['paid']
                                )->orWhereRaw(
                                    "COALESCE(LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.payment_status_label'))), '') = ?",
                                    ['paid']
                                );
                            });
                        });

                    return;
                }

                // Fall back to meta values (covers deployments where payment status is stored in JSON).
                $w->whereRaw(
                    "COALESCE(LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.payment_status'))), '') = ?",
                    ['paid']
                )->orWhereRaw(
                    "COALESCE(LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.payment_status_label'))), '') = ?",
                    ['paid']
                );
            });
        } catch (\Throwable $e) {
            // ignore
        }

        return $q;
    }

    public static function form(FilamentSchema $filamentSchema): FilamentSchema
    {
        return PendingOrderForm::configure($filamentSchema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->paginationMode(PaginationMode::Simple)
            ->searchDebounce('900ms')
            ->splitSearchTerms(false)
            ->columns([

                TextColumn::make('patient_priority_dot')
                    ->label('Priority')
                    ->getStateUsing(function ($record) {
                        $p = optional($record->user)->priority ?? null;

                        if (! is_string($p) || trim($p) === '') {
                            $meta = is_array($record->meta)
                                ? $record->meta
                                : (json_decode($record->meta ?? '[]', true) ?: []);
                            $p = data_get($meta, 'priority');
                        }

                        // Preserve the existing fallback without issuing the same
                        // order lookup again in the tooltip callback.
                        if (! is_string($p) || trim($p) === '') {
                            try {
                                $order = Order::query()
                                    ->select(['id', 'meta'])
                                    ->where('reference', $record->reference)
                                    ->latest('id')
                                    ->first();

                                if ($order) {
                                    $orderMeta = is_array($order->meta)
                                        ? $order->meta
                                        : (json_decode($order->meta ?? '[]', true) ?: []);
                                    $p = data_get($orderMeta, 'priority');
                                }
                            } catch (Throwable $e) {
                                // Preserve the current green fallback if the lookup fails.
                            }
                        }

                        $p = is_string($p) ? strtolower(trim($p)) : null;
                        $resolved = in_array($p, ['red', 'yellow', 'green'], true) ? $p : 'green';

                        $record->setAttribute('resolved_patient_priority', $resolved);

                        return $resolved;
                    })
                    ->formatStateUsing(function ($state) {
                        // Render a small coloured dot instead of emoji for cleaner UI
                        $colour = match ($state) {
                            'red' => '#ef4444',
                            'yellow' => '#eab308',
                            'green' => '#22c55e',
                            default => '#22c55e',
                        };
                        $label = ucfirst(is_string($state) ? $state : 'green');
                        return '<span title="' . e($label) . '" style="display:inline-block;width:12px;height:12px;border-radius:9999px;background:' . $colour . ';"></span>';
                    })
                    ->tooltip(function ($record) {
                        $priority = $record->getAttribute('resolved_patient_priority');

                        if (! is_string($priority) || $priority === '') {
                            $priority = 'green';
                        }

                        return ucfirst($priority);
                    })
                    ->html()
                    ->extraAttributes(['style' => 'text-align:center; width:5rem']),
                
                TextColumn::make('reference')
                    ->label('Ref')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->copyMessage('Reference copied')
                    ->toggleable(),

                TextColumn::make('paid_at')
                    ->label('Paid At')
                    ->formatStateUsing(function ($state, $record) {
                        $meta = is_array($record->meta)
                            ? $record->meta
                            : (json_decode($record->meta ?? '[]', true) ?: []);

                        $paidAt = data_get($meta, 'paid_at') ?: $state;

                        if (! $paidAt) {
                            return '—';
                        }

                        try {
                            return Carbon::parse($paidAt)
                                ->setTimezone('Europe/London')
                                ->format('d M Y, H:i');
                        } catch (Throwable $e) {
                            return (string) $paidAt;
                        }
                    })
                    ->sortable()
                    ->toggleable(),

            
                TextColumn::make('service_name')
                    ->label('Order Service')
                    ->getStateUsing(function ($record) {
                        $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                        $name = data_get($meta, 'service')
                            ?: data_get($meta, 'serviceName')
                            ?: data_get($meta, 'treatment')
                            ?: data_get($meta, 'title');

                        // Only perform the fallback lookup when the metadata does not
                        // already contain a useful service name.
                        if (! $name || stripos((string) $name, 'weight management') !== false || stripos((string) $name, 'service') !== false) {
                            $sid = data_get($meta, 'consultation_session_id')
                                ?? data_get($meta, 'consultation.sessionId');

                            if ($sid) {
                                try {
                                    $slug = DB::table('consultation_sessions')
                                        ->where('id', $sid)
                                        ->value('service_slug');

                                    if ($slug) {
                                        $name = ucwords(str_replace(['-', '_'], ' ', $slug));
                                    }
                                } catch (Throwable $e) {
                                    // Preserve the existing metadata fallback.
                                }
                            }
                        }

                        return $name ?: 'Service';
                    }),

                TextColumn::make('order_item')
                    ->label('Order Item')
                    ->getStateUsing(function ($record) {
                        // Helper: normalize collections / JSON strings / keyed containers into a plain array
                        $normalize = function ($value) {
                            if (is_string($value)) {
                                $decoded = json_decode($value, true);
                                if (json_last_error() === JSON_ERROR_NONE) {
                                    $value = $decoded;
                                }
                            }
                            if ($value instanceof Collection) {
                                $value = $value->toArray();
                            }
                            if (is_array($value)) {
                                if (isset($value['items']) && is_array($value['items'])) return $value['items'];
                                if (isset($value['lines']) && is_array($value['lines'])) return $value['lines'];
                                if (isset($value['products']) && is_array($value['products'])) return $value['products'];
                                if (isset($value['data']) && is_array($value['data'])) return $value['data'];
                                // Wrap a single associative product into a list so foreach treats it as one line item
                                $isList = array_keys($value) === range(0, count($value) - 1);
                                if (
                                    !$isList &&
                                    (isset($value['name']) || isset($value['title']) || isset($value['product_name']))
                                ) {
                                    return [$value];
                                }
                            }
                            return is_array($value) ? $value : [];
                        };

                        // Helper: turn a line item into "2 × Name Option", using only structured fields, including nested keys and arrays
                        $lineToString = function ($it) {
                            if (is_string($it)) {
                                return '1 × ' . $it;
                            }
                            if (!is_array($it)) return null;
                            $qty  = (int)($it['qty'] ?? $it['quantity'] ?? 1);
                            if ($qty < 1) $qty = 1;
                            $name = $it['name'] ?? $it['title'] ?? $it['product_name'] ?? null;
                            // Resolve variation strictly from structured fields, allow nested keys and arrays
                            $resolveOpt = function ($row) {
                                $keys = [
                                    'variations', 'variation', 'optionLabel', 'variant', 'dose', 'strength', 'option',
                                    'meta.variations', 'meta.variation', 'meta.optionLabel', 'meta.variant', 'meta.dose', 'meta.strength', 'meta.option',
                                ];
                                foreach ($keys as $k) {
                                    $v = data_get($row, $k);
                                    if ($v !== null && $v !== '') {
                                        if (is_array($v)) {
                                            // If it's an associative array with label/value, prefer label
                                            if (array_key_exists('label', $v)) return (string) $v['label'];
                                            if (array_key_exists('value', $v)) return (string) $v['value'];
                                            // Otherwise join scalar parts with space
                                            $flat = [];
                                            foreach ($v as $vv) {
                                                if (is_array($vv)) {
                                                    if (isset($vv['label'])) $flat[] = (string) $vv['label'];
                                                    elseif (isset($vv['value'])) $flat[] = (string) $vv['value'];
                                                } else {
                                                    $flat[] = (string) $vv;
                                                }
                                            }
                                            $j = trim(implode(' ', array_filter($flat, fn($s) => $s !== '')));
                                            if ($j !== '') return $j;
                                            continue;
                                        }
                                        return (string) $v;
                                    }
                                }
                                // options[] or attributes[]: join first or all labels
                                if (is_array($row['options'] ?? null)) {
                                    $optParts = [];
                                    foreach ($row['options'] as $op) {
                                        if (is_array($op)) {
                                            $optParts[] = $op['label'] ?? $op['value'] ?? null;
                                        }
                                    }
                                    $opt = trim(implode(' ', array_filter(array_map('strval', array_filter($optParts)))));
                                    if ($opt !== '') return $opt;
                                }
                                if (is_array($row['attributes'] ?? null)) {
                                    $optParts = [];
                                    foreach ($row['attributes'] as $op) {
                                        if (is_array($op)) {
                                            $optParts[] = $op['label'] ?? $op['value'] ?? null;
                                        }
                                    }
                                    $opt = trim(implode(' ', array_filter(array_map('strval', array_filter($optParts)))));
                                    if ($opt !== '') return $opt;
                                }
                                return null;
                            };
                            $opt = $resolveOpt($it);
                            $parts = [];
                            $parts[] = $qty . ' ×';
                            if ($name) $parts[] = $name;
                            if ($opt)  $parts[] = $opt;
                            return trim(implode(' ', $parts)) ?: null;
                        };

                        // Collect items from most common locations
                        $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                        $candidates = [
                            data_get($meta, 'items'),
                            data_get($meta, 'products'),
                            data_get($meta, 'lines'),
                            data_get($meta, 'line_items'),
                            data_get($meta, 'cart.items'),
                            $record->products ?? null,
                            $record->items ?? null,
                            $record->lines ?? null,
                            $record->line_items ?? null
                        ];

                        $items = [];
                        foreach ($candidates as $cand) {
                            $arr = $normalize($cand);
                            if (!empty($arr)) {
                                $items = $arr;
                                break;
                            }
                        }

                        // Build labels for all items
                        $labels = [];
                        foreach ($items as $it) {
                            $label = $lineToString($it);
                            if ($label) $labels[] = $label;
                        }

                        // If nothing found, try single-product scattered keys
                        if (empty($labels)) {
                            $qty  = data_get($meta, 'qty')
                                ?? data_get($meta, 'quantity')
                                ?? data_get($meta, 'selectedProduct.qty')
                                ?? data_get($meta, 'selected_product.qty')
                                ?? data_get($meta, 'order.qty')
                                ?? data_get($meta, 'order.quantity')
                                ?? 1;

                            $name = data_get($meta, 'product_name')
                                ?? data_get($meta, 'product')
                                ?? data_get($meta, 'selectedProduct.name')
                                ?? data_get($meta, 'selected_product.name')
                                ?? data_get($meta, 'medication.name')
                                ?? data_get($meta, 'drug.name')
                                ?? data_get($meta, 'product.name')
                                ?? data_get($meta, 'item.name')
                                ?? data_get($meta, 'line.name')
                                ?? data_get($meta, 'cart.item.name');

                            $opt  = data_get($meta, 'selectedProduct.variations')
                                ?? data_get($meta, 'selected_product.variations')
                                ?? data_get($meta, 'selectedProduct.optionLabel')
                                ?? data_get($meta, 'selected_product.optionLabel')
                                ?? data_get($meta, 'selectedProduct.variant')
                                ?? data_get($meta, 'selected_product.variant')
                                ?? data_get($meta, 'selectedProduct.dose')
                                ?? data_get($meta, 'selected_product.dose')
                                ?? data_get($meta, 'selectedProduct.strength')
                                ?? data_get($meta, 'selected_product.strength')
                                ?? data_get($meta, 'strength')
                                ?? data_get($meta, 'dose')
                                ?? data_get($meta, 'variant')
                                ?? data_get($meta, 'option')
                                ?? null;

                            if ($name) {
                                $labels[] = trim(((int)$qty ?: 1) . ' × ' . $name . ($opt ? ' ' . $opt : ''));
                            }
                        }

                        // Join all labels with line breaks so the table cell shows multiple lines
                        if (!empty($labels)) {
                            return implode("\n", $labels);
                        }

                        return null;
                    })
                    ->formatStateUsing(fn ($state) => $state ? nl2br(e($state)) : null)
                    ->html()
                    ->wrap()
                    ->toggleable(),

                // Appointment Type (New / Transfer / Reorder)
                TextColumn::make('type')
                    ->label('Type')
                    ->getStateUsing(function ($record) {
                        $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                        $norm = fn ($v) => strtolower(trim((string) $v));

                        $raw  = $norm(data_get($meta, 'type'));
                        $mode = $norm(data_get($meta, 'mode') ?? data_get($meta, 'flow'));
                        $path = $norm(data_get($meta, 'path') ?? data_get($meta, 'source_url') ?? data_get($meta, 'referer'));
                        $svc  = $norm(data_get($meta, 'service') ?? data_get($meta, 'serviceName') ?? data_get($meta, 'title') ?? '');
                        $ref  = strtoupper((string) ($record->reference ?? ''));

                        $isReorder = in_array($raw, ['reorder','repeat','re-order','repeat-order'], true)
                            || in_array($mode, ['reorder','repeat'], true)
                            || str_contains($path, '/reorder')
                            || preg_match('/^PTC[A-Z]*R\d{6}$/', $ref)
                            || str_contains($svc, 'reorder') || str_contains($svc, 'repeat') || str_contains($svc, 're-order');

                        $isNhs = ($raw === 'nhs')
                            || preg_match('/^PTC[A-Z]*H\d{6}$/', $ref)
                            || str_contains($svc, 'nhs');

                        $isNew = ($raw === 'new')
                            || preg_match('/^PTC[A-Z]*N\d{6}$/', $ref);

                        if ($isReorder) return 'Reorder';
                        if ($isNhs)     return 'NHS';
                        if ($isNew)     return 'New';
                        return null;
                    })
                    ->toggleable(),

                TextColumn::make('customer')
                    ->label('Customer')
                    ->getStateUsing(function ($record) {
                        $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);

                        $pick = function ($arr, array $keys) {
                            foreach ($keys as $k) {
                                $v = data_get($arr, $k);
                                if (is_string($v) && trim($v) !== '') {
                                    return trim($v);
                                }
                            }
                            return null;
                        };

                        // Try structured first and last names across many common shapes
                        $first = $pick($meta, [
                            'firstName', 'first_name', 'patient.firstName', 'patient.first_name',
                            'customer.first_name', 'customer.given_name', 'contact.first_name', 'answers.first_name',
                            'personal.first_name', 'personal.firstName', 'form.personal.first_name', 'form.personal.firstName',
                            'billingAddress.first_name', 'shippingAddress.first_name', 'patient.first',
                        ]);

                        $last = $pick($meta, [
                            'lastName', 'last_name', 'patient.lastName', 'patient.last_name',
                            'customer.last_name', 'customer.family_name', 'contact.last_name', 'answers.last_name',
                            'personal.last_name', 'personal.lastName', 'form.personal.last_name', 'form.personal.lastName',
                            'billingAddress.last_name', 'shippingAddress.last_name', 'patient.last',
                        ]);

                        // Full name fields if present
                        $full = $pick($meta, [
                            'name', 'full_name', 'fullName',
                            'patient.name', 'patient.full_name',
                            'customer.name', 'contact.name', 'answers.name',
                        ]);

                        if (!$full) {
                            $combined = trim(trim((string) $first) . ' ' . trim((string) $last));
                            if ($combined !== '') {
                                $full = $combined;
                            }
                        }

                        // Fall back to the related user, if any
                        if (!$full && isset($record->user)) {
                            $userCombined = trim(trim((string) ($record->user->first_name ?? '')) . ' ' . trim((string) ($record->user->last_name ?? '')));
                            $full = $userCombined !== '' ? $userCombined : ($record->user->name ?? null);
                        }

                        return $full ?: '—';
                    })
                    ->searchable(true, function (Builder $query, string $search): Builder {
                        $like = '%' . $search . '%';

                        return $query->where(function (Builder $q) use ($like) {
                            // Search common name/email shapes inside meta JSON
                            $q->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.firstName')) LIKE ?", [$like])
                              ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.first_name')) LIKE ?", [$like])
                              ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.lastName')) LIKE ?", [$like])
                              ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.last_name')) LIKE ?", [$like])
                              ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.name')) LIKE ?", [$like])
                              ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.full_name')) LIKE ?", [$like])
                              ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.email')) LIKE ?", [$like])

                              // Patient/customer nested shapes
                              ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.patient.first_name')) LIKE ?", [$like])
                              ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.patient.last_name')) LIKE ?", [$like])
                              ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.patient.name')) LIKE ?", [$like])
                              ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.customer.first_name')) LIKE ?", [$like])
                              ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.customer.last_name')) LIKE ?", [$like])
                              ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.customer.name')) LIKE ?", [$like])

                              // Related user model (first_name/last_name/email)
                              ->orWhereHas('user', function ($uq) use ($like) {
                                  $uq->where('first_name', 'like', $like)
                                     ->orWhere('last_name', 'like', $like)
                                     ->orWhereRaw("concat_ws(' ', first_name, last_name) like ?", [$like])
                                     ->orWhere('email', 'like', $like);
                              })

                              // Direct order reference search
                              ->orWhere('reference', 'like', $like);
                        });
                    })
                    ->toggleable(),

                    TextColumn::make('appointment_datetime')
                        ->label('Appointment')
                        ->getStateUsing(function ($record) {
                            if (! $record) {
                                return null;
                            }

                            $meta = is_array($record->meta)
                                ? $record->meta
                                : (json_decode($record->meta ?? '[]', true) ?: []);

                            $appointmentAt = data_get($meta, 'appointment_at')
                                ?? data_get($meta, 'appointment_start_at')
                                ?? data_get($meta, 'appointment_start')
                                ?? data_get($meta, 'appointment_datetime')
                                ?? data_get($meta, 'appointmentDateTime')
                                ?? data_get($meta, 'appointment.start_at')
                                ?? data_get($meta, 'booking.start_at');

                            if (! $appointmentAt) {
                                $date = data_get($meta, 'booking_date')
                                    ?? data_get($meta, 'consultation_date')
                                    ?? data_get($meta, 'appointment_date');

                                $time = data_get($meta, 'booking_time')
                                    ?? data_get($meta, 'consultation_time')
                                    ?? data_get($meta, 'appointment_time');

                                if ($date && $time) {
                                    $appointmentAt = trim((string) $date) . ' ' . trim((string) $time);
                                } elseif ($date) {
                                    $appointmentAt = $date;
                                }
                            }

                            if (! $appointmentAt) {
                                try {
                                    $appointmentAt = Appointment::query()
                                        ->where(function ($query) use ($record) {
                                            if (! empty($record->id)) {
                                                $query->orWhere('order_id', $record->id);
                                            }

                                            if (! empty($record->reference)) {
                                                $query->orWhere('order_reference', $record->reference);
                                            }
                                        })
                                        ->latest('id')
                                        ->value('start_at');
                                } catch (Throwable $e) {
                                    // Preserve the empty appointment fallback.
                                }
                            }

                            if (! $appointmentAt) {
                                return null;
                            }

                            try {
                                return Carbon::parse($appointmentAt)
                                    ->timezone('Europe/London')
                                    ->format('d M Y, H:i');
                            } catch (Throwable $e) {
                                return (string) $appointmentAt;
                            }
                        })
                        ->placeholder('—')
                        ->sortable(false)
                        ->toggleable(),
            ])
            ->defaultPaginationPageOption(25)
            ->paginationPageOptions([25, 50, 100])
            ->filters([
                SelectFilter::make('type')
                    ->label('Type')
                    ->options([
                        'new' => 'New',
                        'reorder' => 'Reorder',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $val = strtolower((string)($data['value'] ?? ''));
                        if ($val === '') return $query;

                        return $query->where(function (Builder $q) use ($val) {
                            // meta.type exact
                            $q->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.type'))) = ?", [$val])
                            ->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.\"type\"'))) = ?", [$val]);

                            // reference patterns
                            if ($val === 'reorder') {
                                $q->orWhere('reference', 'REGEXP', '^PTC[A-Z]*R[0-9]{6}$');
                            } elseif ($val === 'new') {
                                $q->orWhere('reference', 'REGEXP', '^PTC[A-Z]*N[0-9]{6}$');
                            }

                            // service name hints
                            if ($val === 'reorder') {
                                $q->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.service'))) LIKE '%reorder%'")
                                ->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.service'))) LIKE '%repeat%'")
                                ->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.serviceName'))) LIKE '%reorder%'")
                                ->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.serviceName'))) LIKE '%repeat%'")
                                ->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.title'))) LIKE '%reorder%'")
                                ->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.title'))) LIKE '%repeat%'");
                            }
                        });
                    }),

                    
            ])
            ->recordActions([
                Action::make('viewOrder')
                    ->label('View Order')
                    ->button()
                    ->color('primary')
                    ->modalHeading(function ($record) {
                        if (! $record) {
                            return 'Order Details';
                        }
                        $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                        $name = data_get($meta, 'service')
                            ?: data_get($meta, 'serviceName')
                            ?: data_get($meta, 'treatment')
                            ?: data_get($meta, 'title')
                            ?: 'Weight Management Service';
                        return $name ?: 'Order Details';
                    })
                    ->modalDescription(function ($record) {
                        $ref = e(optional($record)->reference ?? '—');

                        $html = '<div class="space-y-1">'
                            . '<div><span class="text-xs text-gray-400">Order Ref: ' . $ref . '</span></div>';

                        $reviewBanner = static::sixMonthReviewBannerForPending($record);
                        if ($reviewBanner) {
                            $html .= '<div style="margin-top:10px;padding:12px 14px;border-radius:10px;border:1px solid rgba(251,191,36,0.45);background:rgba(245,158,11,0.12);box-shadow:inset 0 0 0 1px rgba(251,191,36,0.08);">'
                                . '<span style="display:block;font-size:14px;line-height:1.5;font-weight:700;color:#fcd34d;">' . e($reviewBanner) . '</span>'
                                . '</div>';
                        }

                        try {
                            $matches = static::findSimilarUsersForPending($record);
                            if ($matches->isNotEmpty()) {
                                $labels = [];
                                foreach ($matches as $m) {
                                    $label = trim(trim((string) ($m->first_name ?? '')) . ' ' . trim((string) ($m->last_name ?? '')));
                                    if ($label === '') {
                                        $label = (string) ($m->email ?? ('User #' . $m->getKey()));
                                    }
                                    if ($label !== '') {
                                        $labels[] = $label;
                                    }
                                }

                                $labels = array_values(array_unique($labels));
                                $shown = array_slice($labels, 0, 3);
                                $text = implode(', ', array_map('e', $shown));

                                $suffix = '';
                                $remaining = max(0, count($labels) - count($shown));
                                if ($remaining > 0) {
                                    $suffix = ' and ' . $remaining . ' more';
                                }

                                $html .= '<div><span class="text-xs text-rose-400">This patient has similar attributes as ' . $text . $suffix . '.</span></div>';
                            }
                        } catch (\Throwable $e) {
                            // ignore
                        }

                        $html .= '</div>';

                        return new \Illuminate\Support\HtmlString($html);
                    })
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->extraModalFooterActions([
                        Action::make('emailSixMonthReview')
                            ->label('Email 6 Months Review')
                            ->icon('heroicon-o-envelope')
                            ->color('warning')
                            ->requiresConfirmation()
                            ->modalHeading('Email 6 Months Review')
                            ->modalDescription('Send the patient an email asking them to complete their six-month weight management review?')
                            ->modalSubmitActionLabel('Send email')
                            ->visible(fn ($record): bool => static::sixMonthReviewBannerForPending($record) !== null)
                            ->action(function ($record): void {
                                if (! $record) {
                                    Notification::make()
                                        ->title('Order not found')
                                        ->danger()
                                        ->send();
                                    return;
                                }

                                $meta = is_array($record->meta)
                                    ? $record->meta
                                    : (json_decode($record->meta ?? '[]', true) ?: []);

                                $email = trim((string) (
                                    data_get($meta, 'email')
                                    ?: data_get($meta, 'patient.email')
                                    ?: optional($record->user)->email
                                    ?: ''
                                ));

                                if ($email === '') {
                                    Notification::make()
                                        ->title('No patient email address found')
                                        ->danger()
                                        ->send();
                                    return;
                                }

                                $firstName = trim((string) (
                                    data_get($meta, 'firstName')
                                    ?: data_get($meta, 'first_name')
                                    ?: data_get($meta, 'patient.first_name')
                                    ?: optional($record->user)->first_name
                                    ?: ''
                                ));

                                $name = $firstName !== '' ? $firstName : 'there';
                                $reference = trim((string) ($record->reference ?? ''));
                                $subject = 'Your six-month weight management review – Pharmacy Express';

                                $body = implode("\n", [
                                    'Dear ' . $name . ',',
                                    '',
                                    'It is time to complete your six-month weight management review with Pharmacy Express.',
                                    '',
                                    'This review helps our clinical team assess your progress, current weight, treatment response, side effects, and whether your treatment remains appropriate and safe.',
                                    '',
                                    'Please reply to this email or contact Pharmacy Express so that we can complete your review.',
                                    '',
                                    $reference !== '' ? 'Order reference: ' . $reference : '',
                                    '',
                                    'Kind regards,',
                                    'Pharmacy Express',
                                ]);

                                $body = collect(explode("\n", $body))
                                    ->filter(fn ($line, $index) => $line !== null)
                                    ->implode("\n");

                                try {
                                    $fromAddress = config('mail.from.address') ?: 'info@pharmacy-express.co.uk';
                                    $fromName = config('mail.from.name') ?: 'Pharmacy Express';

                                    Mail::raw($body, function ($message) use ($email, $subject, $fromAddress, $fromName) {
                                        $message->from($fromAddress, $fromName)
                                            ->to($email)
                                            ->subject($subject);
                                    });

                                    Notification::make()
                                        ->title('Six-month review email sent')
                                        ->body('Email sent to ' . $email)
                                        ->success()
                                        ->send();
                                } catch (Throwable $e) {
                                    report($e);

                                    Notification::make()
                                        ->title('Could not send six-month review email')
                                        ->body(Str::limit($e->getMessage(), 180))
                                        ->danger()
                                        ->send();
                                }
                            }),
                    ])
                    ->modalWidth('5xl')
                    ->schema([
                        // Top two-column layout to "squeeze" content
                        Grid::make(12)->schema([
                            // LEFT COLUMN: Patient first
                            Section::make('Patient Details')
                                ->columnSpan(8)
                                ->schema([
                                    Grid::make(2)->schema([
                                        TextEntry::make('patient_first_name')
                                            ->label('First Name')
                                            ->getStateUsing(function ($record) {
                                                if (! $record) { return null; }
                                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                                foreach (['firstName', 'first_name', 'patient.firstName', 'patient.first_name'] as $key) {
                                                    $v = data_get($meta, $key);
                                                    if ($v) return $v;
                                                }
                                                return $record->user->first_name ?? null;
                                            }),
                                        TextEntry::make('patient_last_name')
                                            ->label('Last Name')
                                            ->getStateUsing(function ($record) {
                                                if (! $record) { return null; }
                                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                                foreach (['lastName', 'last_name', 'patient.lastName', 'patient.last_name'] as $key) {
                                                    $v = data_get($meta, $key);
                                                    if ($v) return $v;
                                                }
                                                return $record->user->last_name ?? null;
                                            }),
                                        TextEntry::make('dob')
                                            ->label('DOB')
                                            ->getStateUsing(function ($record) {
                                                if (! $record) { return null; }
                                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                                foreach (['dob','dateOfBirth','patient.dob','patient.dateOfBirth'] as $k) {
                                                    $v = data_get($meta, $k);
                                                    if ($v) return $v;
                                                }
                                                return $record->user->dob ?? null;
                                            })
                                            ->formatStateUsing(function ($state) {
                                                if (empty($state)) return null;
                                                try { return Carbon::parse($state)->format('d-m-Y'); } catch (Throwable) { return $state; }
                                            }),
                                        TextEntry::make('meta.email')
                                            ->label('Email')
                                            ->getStateUsing(function ($record) {
                                                if (! $record) { return null; }
                                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                                return data_get($meta, 'email') ?: ($record->user->email ?? null);
                                            }),
                                        TextEntry::make('meta.phone')
                                            ->label('Phone')
                                            ->getStateUsing(function ($record) {
                                                if (! $record) { return null; }
                                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                                return data_get($meta, 'phone') ?: ($record->user->phone ?? null);
                                            }),
                                        TextEntry::make('created_at')
                                            ->label('Created')
                                            ->formatStateUsing(function ($state, $record) {
                                                $createdAt = null;

                                                try {
                                                    $createdAt = method_exists($record, 'getRawOriginal')
                                                        ? $record->getRawOriginal('created_at')
                                                        : null;
                                                } catch (Throwable $e) {
                                                    $createdAt = null;
                                                }

                                                $createdAt = $createdAt ?: $state;

                                                if (! $createdAt) {
                                                    return '—';
                                                }

                                                try {
                                                    return Carbon::parse($createdAt, 'UTC')
                                                        ->timezone('Europe/London')
                                                        ->format('d-m-Y H:i');
                                                } catch (Throwable $e) {
                                                    return (string) $createdAt;
                                                }
                                            }),
                                        TextEntry::make('patient_address_block')
                                            ->label('Home address')
                                            ->columnSpan(1)
                                            ->getStateUsing(function ($record) {
                                                if (! $record) { return null; }
                                                $pick = function (array $arr, array $keys) {
                                                    foreach ($keys as $k) {
                                                        $v = data_get($arr, $k);
                                                        if (is_string($v) && trim($v) !== '') return trim($v);
                                                    }
                                                    return null;
                                                };

                                                // 1) Meta-first lookup across common shapes
                                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                                $a1 = $pick($meta, [
                                                    'address1','address_1','patient.address1','patient.address_1',
                                                    'billingAddress.address1','billingAddress.address_1','shippingAddress.address1','shippingAddress.address_1',
                                                    'address.line1','address.line_1','line1','line_1',
                                                ]);
                                                $a2 = $pick($meta, [
                                                    'address2','address_2','patient.address2','patient.address_2',
                                                    'billingAddress.address2','billingAddress.address_2','shippingAddress.address2','shippingAddress.address_2',
                                                    'address.line2','address.line_2','line2','line_2',
                                                ]);
                                                $city = $pick($meta, [
                                                    'city','town','patient.city','patient.town',
                                                    'billingAddress.city','shippingAddress.city',
                                                    'address.city',
                                                ]);
                                                $pc = $pick($meta, [
                                                    'postcode','post_code','zip','zip_code','patient.postcode','patient.post_code',
                                                    'billingAddress.postcode','shippingAddress.postcode',
                                                    'address.postcode',
                                                ]);
                                                $country = $pick($meta, [
                                                    'country','patient.country','billingAddress.country','shippingAddress.country','address.country',
                                                ]);

                                                // 2) If mostly empty, fall back to related user's address fields if present
                                                if (!$a1 && optional($record->user)) {
                                                    $u = $record->user;
                                                    $a1 = $a1 ?: ($u->address1 ?? $u->address_1 ?? null);
                                                    $a2 = $a2 ?: ($u->address2 ?? $u->address_2 ?? null);
                                                    $city = $city ?: ($u->city ?? $u->town ?? null);
                                                    $pc = $pc ?: ($u->postcode ?? $u->post_code ?? $u->zip ?? null);
                                                    $country = $country ?: ($u->country ?? null);
                                                }

                                                $lines = array_values(array_filter([
                                                    $a1,
                                                    $a2,
                                                    trim(trim((string)$city) . ' ' . trim((string)$pc)) ?: null,
                                                    $country,
                                                ], fn($v) => is_string($v) && $v !== ''));

                                                if (empty($lines)) {
                                                    return '—';
                                                }

                                                return implode("\n", $lines);
                                            })
                                            ->formatStateUsing(fn ($state) => $state ? nl2br(e($state)) : '—')
                                            ->html(),
                                        TextEntry::make('patient_shipping_address_block')
                                            ->label('Shipping address')
                                            ->columnSpan(1)
                                            ->getStateUsing(function ($record) {
                                                if (! $record) { return null; }
                                                $pick = function (array $arr, array $keys) {
                                                    foreach ($keys as $k) {
                                                        $v = data_get($arr, $k);
                                                        if (is_string($v) && trim($v) !== '') return trim($v);
                                                    }
                                                    return null;
                                                };

                                                // Prefer explicit shipping or delivery shapes
                                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                                $a1 = $pick($meta, [
                                                    'shippingAddress.address1','shippingAddress.address_1','deliveryAddress.address1','deliveryAddress.address_1',
                                                    'shipping.address1','shipping.address_1','delivery.address1','delivery.address_1',
                                                    'address.shipping.line1','address.delivery.line1','shipping.line1','delivery.line1',
                                                ]);
                                                $a2 = $pick($meta, [
                                                    'shippingAddress.address2','shippingAddress.address_2','deliveryAddress.address2','deliveryAddress.address_2',
                                                    'shipping.address2','shipping.address_2','delivery.address2','delivery.address_2',
                                                    'address.shipping.line2','address.delivery.line2','shipping.line2','delivery.line2',
                                                ]);
                                                $city = $pick($meta, [
                                                    'shippingAddress.city','deliveryAddress.city','shipping.city','delivery.city',
                                                    'address.shipping.city','address.delivery.city',
                                                ]);
                                                $pc = $pick($meta, [
                                                    'shippingAddress.postcode','shippingAddress.post_code','deliveryAddress.postcode','deliveryAddress.post_code',
                                                    'shipping.postcode','delivery.postcode','shipping.zip','delivery.zip',
                                                    'address.shipping.postcode','address.delivery.postcode',
                                                ]);
                                                $country = $pick($meta, [
                                                    'shippingAddress.country','deliveryAddress.country','shipping.country','delivery.country',
                                                    'address.shipping.country','address.delivery.country',
                                                ]);

                                                // If not present, fall back to generic meta keys or user shipping fields
                                                if (!$a1) {
                                                    $a1 = $a1 ?: $pick($meta, ['address.shipping.line1','address.line1','line1','address1','address_1']);
                                                    $a2 = $a2 ?: $pick($meta, ['address.shipping.line2','address.line2','line2','address2','address_2']);
                                                    $city = $city ?: $pick($meta, ['address.shipping.city','address.city','city','town']);
                                                    $pc = $pc ?: $pick($meta, ['address.shipping.postcode','address.postcode','postcode','post_code','zip','zip_code']);
                                                    $country = $country ?: $pick($meta, ['address.shipping.country','address.country','country']);
                                                }

                                                // User fallbacks if available
                                                if (!$a1 && optional($record->user)) {
                                                    $u = $record->user;
                                                    // try common custom columns for shipping
                                                    $a1 = $a1 ?: ($u->shipping_address1 ?? $u->shipping_address_1 ?? null);
                                                    $a2 = $a2 ?: ($u->shipping_address2 ?? $u->shipping_address_2 ?? null);
                                                    $city = $city ?: ($u->shipping_city ?? null);
                                                    $pc = $pc ?: ($u->shipping_postcode ?? $u->shipping_post_code ?? $u->shipping_zip ?? null);
                                                    $country = $country ?: ($u->shipping_country ?? null);
                                                    // fall back to home if shipping not set
                                                    if (!$a1) {
                                                        $a1 = $u->address1 ?? $u->address_1 ?? null;
                                                        $a2 = $a2 ?: ($u->address2 ?? $u->address_2 ?? null);
                                                        $city = $city ?: ($u->city ?? $u->town ?? null);
                                                        $pc = $pc ?: ($u->postcode ?? $u->post_code ?? $u->zip ?? null);
                                                        $country = $country ?: ($u->country ?? null);
                                                    }
                                                }

                                                $lines = array_values(array_filter([
                                                    $a1,
                                                    $a2,
                                                    trim(trim((string)$city) . ' ' . trim((string)$pc)) ?: null,
                                                    $country,
                                                ], fn($v) => is_string($v) && $v !== ''));

                                                if (empty($lines)) {
                                                    return '—';
                                                }

                                                return implode("\n", $lines);
                                            })
                                            ->formatStateUsing(fn ($state) => $state ? nl2br(e($state)) : '—')
                                            ->html(),
                                    ]),
                                ]),
                            // RIGHT COLUMN: stack Payment Details over Appointment Date & Time
                            Grid::make(1)
                                ->columnSpan(4)
                                ->schema([
                                    Section::make('Payment Details')
                                        ->schema([
                                            TextEntry::make('payment_status')
                                                ->label('Payment')
                                                ->formatStateUsing(function ($state) {
                                                    $s = strtolower((string) $state);
                                                    return $s === 'paid' ? 'Paid' : ($s === 'unpaid' ? 'Unpaid' : ($s === 'refunded' ? 'Refunded' : ucfirst((string) $state)));
                                                })
                                                ->badge()
                                                ->color(function ($state) {
                                                    $s = strtolower((string) $state);
                                                    return match ($s) {
                                                        'paid' => 'success',
                                                        'unpaid' => 'warning',
                                                        'refunded' => 'danger',
                                                        default => 'gray',
                                                    };
                                                }),
                                        ]),
                                    Section::make('Verification')
                                        ->schema([
                                            \Filament\Schemas\Components\Grid::make(2)->schema([
                                                TextEntry::make('scr_verified_badge')
                                                    ->label('SCR')
                                                    ->getStateUsing(function ($record) {
                                                        if (! $record) { return '—'; }

                                                        $norm = function ($v) {
                                                            if (in_array($v, [true, 1, '1', 'true', 'yes', 'YES', 'Yes'], true)) return 'Yes';
                                                            if (in_array($v, [false, 0, '0', 'false', 'no', 'NO', 'No'], true)) return 'No';
                                                            return null;
                                                        };

                                                        // 1) Pending order meta
                                                        $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                                        $v = $norm(data_get($meta, 'scr_verified'));
                                                        if ($v !== null) return $v;

                                                        // 2) User meta / column
                                                        try {
                                                            $u = $record->user ?? null;
                                                            if ($u) {
                                                                if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'meta')) {
                                                                    $um = is_array($u->meta) ? $u->meta : (json_decode($u->meta ?? '[]', true) ?: []);
                                                                    $uv = $norm(data_get($um, 'scr_verified'));
                                                                    if ($uv !== null) return $uv;
                                                                }
                                                                if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'scr_verified')) {
                                                                    $flat = $norm($u->scr_verified ?? null);
                                                                    if ($flat !== null) return $flat;
                                                                }
                                                            }
                                                        } catch (\Throwable $e) {}

                                                        // 3) Linked order by reference
                                                        try {
                                                            $ord = \App\Models\Order::where('reference', $record->reference)->latest()->first();
                                                            if ($ord) {
                                                                $om = is_array($ord->meta) ? $ord->meta : (json_decode($ord->meta ?? '[]', true) ?: []);
                                                                $ov = $norm(data_get($om, 'scr_verified'));
                                                                if ($ov !== null) return $ov;
                                                            }
                                                        } catch (\Throwable $e) {}

                                                        return '—';
                                                    })
                                                    ->badge()
                                                    ->color(function ($state) {
                                                        $s = strtolower((string) $state);
                                                        return match ($s) {
                                                            'yes' => 'success',
                                                            'no'  => 'danger',
                                                            default => 'gray',
                                                        };
                                                    }),

                                                TextEntry::make('id_verified_badge')
                                                    ->label('ID')
                                                    ->getStateUsing(function ($record) {
                                                        if (! $record) { return '—'; }

                                                        $norm = function ($v) {
                                                            // Treat any "yes" style value as Yes
                                                            if (in_array($v, [true, 1, '1', 'true', 'yes', 'YES', 'Yes'], true)) {
                                                                return 'Yes';
                                                            }

                                                            // Only treat an explicit string "no" as No (not generic falsy like 0 / false)
                                                            if (in_array($v, ['no', 'NO', 'No'], true)) {
                                                                return 'No';
                                                            }

                                                            // Anything else is treated as unknown and will fall back to "—"
                                                            return null;
                                                        };

                                                        // 1) Pending order meta
                                                        $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                                        $v = $norm(data_get($meta, 'id_verified'));
                                                        if ($v !== null) return $v;

                                                        // 2) User meta / column
                                                        try {
                                                            $u = $record->user ?? null;
                                                            if ($u) {
                                                                if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'meta')) {
                                                                    $um = is_array($u->meta) ? $u->meta : (json_decode($u->meta ?? '[]', true) ?: []);
                                                                    $uv = $norm(data_get($um, 'id_verified'));
                                                                    if ($uv !== null) return $uv;
                                                                }
                                                                if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'id_verified')) {
                                                                    $flat = $norm($u->id_verified ?? null);
                                                                    if ($flat !== null) return $flat;
                                                                }
                                                            }
                                                        } catch (\Throwable $e) {}

                                                        // 3) Linked order by reference
                                                        try {
                                                            $ord = \App\Models\Order::where('reference', $record->reference)->latest()->first();
                                                            if ($ord) {
                                                                $om = is_array($ord->meta) ? $ord->meta : (json_decode($ord->meta ?? '[]', true) ?: []);
                                                                $ov = $norm(data_get($om, 'id_verified'));
                                                                if ($ov !== null) return $ov;
                                                            }
                                                        } catch (\Throwable $e) {}

                                                        return '—';
                                                    })
                                                    ->badge()
                                                    ->color(function ($state) {
                                                        $s = strtolower((string) $state);
                                                        return match ($s) {
                                                            'yes' => 'success',
                                                            'no'  => 'danger',
                                                            default => 'gray',
                                                        };
                                                    }),
                                            ]),
                                        ]),
                                    Section::make('Appointment Date & Time')
                                    ->schema([
                                        \Filament\Infolists\Components\TextEntry::make('appointment_datetime')->hiddenLabel(),
                                    ]),
                                ]),
                        ]),
                        static::repeatScrVerificationSection(),
                        Section::make('Admin notes')
                            ->columnSpanFull()
                            ->schema([
                                TextEntry::make('meta.admin_notes')
                                    ->hiddenLabel()
                                    ->getStateUsing(function ($record) {
                                        if (! $record) {
                                            return '—';
                                        }

                                        $meta = is_array($record->meta)
                                            ? $record->meta
                                            : (json_decode($record->meta ?? '[]', true) ?: []);

                                        $notes = data_get($meta, 'admin_notes');

                                        if (blank($notes)) {
                                            return '—';
                                        }

                                        if (is_array($notes)) {
                                            return collect($notes)
                                                ->map(function ($note) {
                                                    if (is_array($note)) {
                                                        return json_encode($note, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                                                    }

                                                    if (is_bool($note)) {
                                                        return $note ? 'true' : 'false';
                                                    }

                                                    return (string) $note;
                                                })
                                                ->filter()
                                                ->implode("\n");
                                        }

                                        return (string) $notes;
                                    })
                                    ->formatStateUsing(fn ($state) => nl2br(e($state)))
                                    ->extraAttributes(function ($record) {
                                        $ts = optional(optional($record)->updated_at)->timestamp ?? time();
                                        $key = optional($record)->getKey() ?? '0';
                                        return ['wire:key' => 'pending-admin-notes-' . $key . '-' . $ts];
                                    })
                                    ->html(),
                            ]),

                        Section::make('6-month review')
                            ->columnSpanFull()
                            ->schema([
                                TextEntry::make('six_month_review_history')
                                    ->hiddenLabel()
                                    ->getStateUsing(fn ($record) => static::sixMonthReviewHistoryForPending($record))
                                    ->formatStateUsing(fn ($state) => $state && $state !== '—' ? nl2br(e($state)) : '—')
                                    ->html(),
                            ]),

                        // Order history (collapsible section like Products and Assessment Answers)
                        Section::make('Order history')
                            ->collapsible()
                            ->collapsed(false)
                            ->schema([
                                ViewEntry::make('order_history_view')
                                    ->hiddenLabel()
                                    ->view('filament.partials.order-history-table')
                                    ->getStateUsing(function ($record) {
                                        if (! $record) return ['rows' => []];

                                        $uid = $record->user_id ?: optional($record->user)->id;
                                        $pid = $record->patient_id;

                                        $q = \App\Models\Order::query()
                                            ->where('status', 'completed')
                                            ->where(function ($w) use ($uid, $pid) {
                                                if ($uid) {
                                                    $w->orWhere('user_id', $uid);
                                                }
                                                if ($pid && \Schema::hasColumn('orders', 'patient_id')) {
                                                    $w->orWhere('patient_id', $pid);
                                                }
                                            });

                                        $orders = $q->latest('id')->limit(25)->get();

                                        $money = function ($o) {
                                            if (isset($o->products_total_minor) && is_numeric($o->products_total_minor)) {
                                                return '£' . number_format(((int) $o->products_total_minor) / 100, 2);
                                            }
                                            $m = is_array($o->meta) ? $o->meta : (json_decode($o->meta ?? '[]', true) ?: []);
                                            $val = data_get($m, 'products_total_minor') ?? data_get($m, 'totalMinor') ?? data_get($m, 'amountMinor');
                                            if (is_numeric($val)) return '£' . number_format(((int) $val) / 100, 2);
                                            $sum = 0;
                                            foreach ((array) (data_get($m, 'items') ?? data_get($m, 'lines') ?? []) as $it) {
                                                if (!is_array($it)) continue;
                                                $qty   = (int) ($it['qty'] ?? $it['quantity'] ?? 1) ?: 1;
                                                $minor = $it['totalMinor'] ?? $it['lineTotalMinor'] ?? $it['amountMinor'] ?? null;
                                                if ($minor === null && isset($it['unitMinor'])) $minor = (int) $it['unitMinor'] * $qty;
                                                if (is_numeric($minor)) $sum += (int) $minor;
                                            }
                                            return $sum > 0 ? '£' . number_format($sum / 100, 2) : '—';
                                        };

                                        $fmtDate = fn($dt) => tap($dt, function (&$x) {
                                            try { $x = \Carbon\Carbon::parse($x)->format('d-m-Y H:i'); } catch (\Throwable) {}
                                        });

                                        $itemsSummary = function ($o) {
                                            $m = is_array($o->meta) ? $o->meta : (json_decode($o->meta ?? '[]', true) ?: []);
                                            $cands = [data_get($m, 'items'), data_get($m, 'lines'), data_get($m, 'products'), data_get($m, 'line_items')];
                                            $items = collect($cands)->first(fn($c) => is_array($c) && count($c)) ?? [];

                                            if (empty($items)) {
                                                $name = data_get($m, 'product_name') ?? data_get($m, 'selectedProduct.name');
                                                if (!$name) return '—';
                                                $qty = (int) (data_get($m, 'qty') ?? data_get($m, 'quantity') ?? 1) ?: 1;
                                                $opt = data_get($m, 'selectedProduct.variations') ?? data_get($m, 'selectedProduct.optionLabel')
                                                    ?? data_get($m, 'variant') ?? data_get($m, 'dose') ?? data_get($m, 'strength');
                                                if (is_array($opt)) $opt = ($opt['label'] ?? $opt['value'] ?? '');
                                                return e(trim("$qty × $name" . ($opt ? " $opt" : '')));
                                            }

                                            $labels = [];
                                            foreach ($items as $it) {
                                                $qty = (int) ($it['qty'] ?? $it['quantity'] ?? 1) ?: 1;
                                                $name = $it['name'] ?? $it['title'] ?? $it['product_name'] ?? 'Item';
                                                $opt = data_get($it, 'variations') ?? data_get($it, 'variation') ?? data_get($it, 'optionLabel')
                                                    ?? data_get($it, 'variant') ?? data_get($it, 'dose') ?? data_get($it, 'strength') ?? data_get($it, 'option');
                                                if (is_array($opt)) $opt = $opt['label'] ?? $opt['value'] ?? implode(' ', array_filter(array_map('strval', $opt)));
                                                $labels[] = e(trim("$qty × $name" . ($opt ? " $opt" : '')));
                                                if (count($labels) >= 2) break;
                                            }
                                            $html = implode('<br>', $labels);
                                            $more = max(0, count($items) - 2);
                                            if ($more) $html .= "<br><span class=\"oh-more\">+{$more} more</span>";
                                            return $html ?: '—';
                                        };
                                        
                                        $weightFromOrder = function ($o) {
                                            $m = is_array($o->meta) ? $o->meta : (json_decode($o->meta ?? '[]', true) ?: []);

                                            $direct = [
                                                data_get($m, 'weight'),
                                                data_get($m, 'weight_kg'),
                                                data_get($m, 'current_weight'),
                                                data_get($m, 'body_weight'),
                                                data_get($m, 'patient_weight'),
                                                data_get($m, 'raf.weight'),
                                                data_get($m, 'raf.weight_kg'),
                                                data_get($m, 'riskAssessment.weight'),
                                                data_get($m, 'riskAssessment.weight_kg'),
                                            ];

                                            foreach ($direct as $v) {
                                                if ($v === null) continue;
                                                $s = trim((string) $v);
                                                if ($s !== '') return e($s);
                                            }

                                            $qa = data_get($m, 'formsQA.raf.qa');
                                            if (is_array($qa)) {
                                                foreach ($qa as $row) {
                                                    $k = strtolower(trim((string) ($row['key'] ?? '')));
                                                    $q = strtolower(trim((string) ($row['question'] ?? '')));
                                                    $looksWeight =
                                                        (str_contains($k, 'weight') || str_contains($q, 'weight')) &&
                                                        !str_contains($k, 'target') &&
                                                        !str_contains($k, 'goal') &&
                                                        !str_contains($q, 'target') &&
                                                        !str_contains($q, 'goal');

                                                    if (! $looksWeight) continue;

                                                    $a = $row['answer'] ?? $row['raw'] ?? null;
                                                    if ($a === null) continue;

                                                    $out = is_array($a)
                                                        ? trim(implode(', ', array_filter(array_map('strval', $a))))
                                                        : trim((string) $a);

                                                    if ($out !== '') return e($out);
                                                }
                                            }

                                            $ra = data_get($m, 'riskAssessment') ?? data_get($m, 'raf');
                                            if (is_array($ra)) {
                                                foreach ($ra as $it) {
                                                    if (!is_array($it)) continue;
                                                    $key = strtolower(trim((string) ($it['key'] ?? $it['label'] ?? $it['question'] ?? '')));
                                                    if (!str_contains($key, 'weight')) continue;
                                                    if (str_contains($key, 'target') || str_contains($key, 'goal')) continue;

                                                    $val = $it['value'] ?? $it['answer'] ?? $it['raw'] ?? $it['response'] ?? null;
                                                    if ($val === null) continue;

                                                    $out = is_array($val)
                                                        ? trim(implode(', ', array_filter(array_map('strval', $val))))
                                                        : trim((string) $val);

                                                    if ($out !== '') return e($out);
                                                }
                                            }

                                            return '—';
                                        };

                                        $bmiFromOrder = function ($o) {
                                            $m = is_array($o->meta) ? $o->meta : (json_decode($o->meta ?? '[]', true) ?: []);

                                            $direct = [
                                                data_get($m, 'bmi'),
                                                data_get($m, 'BMI'),
                                                data_get($m, 'body_mass_index'),
                                                data_get($m, 'body-mass-index'),
                                                data_get($m, 'current_bmi'),
                                                data_get($m, 'patient_bmi'),
                                                data_get($m, 'raf.bmi'),
                                                data_get($m, 'riskAssessment.bmi'),
                                            ];

                                            foreach ($direct as $v) {
                                                if ($v === null) continue;
                                                $s = trim((string) $v);
                                                if ($s !== '') return e($s);
                                            }

                                            $qa = data_get($m, 'formsQA.raf.qa');
                                            if (is_array($qa)) {
                                                foreach ($qa as $row) {
                                                    $k = strtolower(trim((string) ($row['key'] ?? '')));
                                                    $q = strtolower(trim((string) ($row['question'] ?? '')));
                                                    $looksBmi =
                                                        $k === 'bmi'
                                                        || str_contains($k, 'body_mass_index')
                                                        || str_contains($k, 'body-mass-index')
                                                        || preg_match('/\bbmi\b/', $q)
                                                        || str_contains($q, 'body mass index');

                                                    if (! $looksBmi) continue;

                                                    $a = $row['answer'] ?? $row['raw'] ?? null;
                                                    if ($a === null) continue;

                                                    $out = is_array($a)
                                                        ? trim(implode(', ', array_filter(array_map('strval', $a))))
                                                        : trim((string) $a);

                                                    if ($out !== '') return e($out);
                                                }
                                            }

                                            $ra = data_get($m, 'riskAssessment') ?? data_get($m, 'raf');
                                            if (is_array($ra)) {
                                                foreach ($ra as $it) {
                                                    if (!is_array($it)) continue;
                                                    $key = strtolower(trim((string) ($it['key'] ?? $it['label'] ?? $it['question'] ?? '')));
                                                    $looksBmi =
                                                        $key === 'bmi'
                                                        || str_contains($key, 'body_mass_index')
                                                        || str_contains($key, 'body-mass-index')
                                                        || preg_match('/\bbmi\b/', $key)
                                                        || str_contains($key, 'body mass index');

                                                    if (! $looksBmi) continue;

                                                    $val = $it['value'] ?? $it['answer'] ?? $it['raw'] ?? $it['response'] ?? null;
                                                    if ($val === null) continue;

                                                    $out = is_array($val)
                                                        ? trim(implode(', ', array_filter(array_map('strval', $val))))
                                                        : trim((string) $val);

                                                    if ($out !== '') return e($out);
                                                }
                                            }

                                            return '—';
                                        };

                                        $rows = [];
                                        foreach ($orders as $o) {
                                            $rows[] = [
                                                'ref'     => e($o->reference ?? ('#' . $o->id)),
                                                'created' => $fmtDate($o->created_at) ?? '',
                                                'items'   => $itemsSummary($o), // already escaped with <br>
                                                'weight'  => $weightFromOrder($o),
                                                'bmi'     => $bmiFromOrder($o),
                                                'total'   => $money($o),
                                                'url'     => "/admin/orders/completed-orders/{$o->id}/details",
                                            ];
                                        }

                                        return ['rows' => $rows];
                                    }),
                            ]),
                        // Products (from order meta or booking relation)
                        Section::make(function ($record) {
                            if (! $record) {
                                return 'Products';
                            }
                            // Build normalized products array to derive a dynamic title like: Products (N)
                            $items = [];
                            $candidates = [
                                'meta.items',
                                'meta.lines',
                                'meta.products',
                                'meta.line_items',
                                'meta.cart.items',
                            ];
                            foreach ($candidates as $path) {
                                $arr = data_get($record, $path);
                                if (is_array($arr) && count($arr)) { $items = $arr; break; }
                            }
                            $count = is_countable($items) ? count($items) : 0;
                            return $count ? 'Products (' . $count . ')' : 'Products';
                        })
                            ->collapsible()
                            ->collapsed(false)
                            ->schema([
                                RepeatableEntry::make('products')
                                    ->hiddenLabel()
                                    ->getStateUsing(function ($record) {
                                        if (! $record) {
                                            return [];
                                        }
                                        // Normalize various meta shapes into a uniform array of { name, qty, priceMinor }
                                        $items = null;
                                        $candidates = [
                                            'meta.items',
                                            'meta.lines',
                                            'meta.products',
                                            'meta.line_items',
                                            'meta.cart.items',
                                        ];
                                        foreach ($candidates as $path) {
                                            $arr = data_get($record, $path);
                                            if (is_array($arr) && count($arr)) { $items = $arr; break; }
                                        }
                                        // If we have a single associative product object, wrap it so we treat it as one item
                                        if (is_array($items)) {
                                            $isList = array_keys($items) === range(0, count($items) - 1);
                                            if (
                                                !$isList &&
                                                (isset($items['name']) || isset($items['title']) || isset($items['product_name']))
                                            ) {
                                                $items = [$items];
                                            }
                                        }
                                        // Cache item count for downstream fallbacks
                                        $__itemsCount = is_array($items) ? count($items) : 0;
                                        if (!is_array($items) || empty($items)) return [];

                                        $out = [];
                                        foreach ($items as $it) {
                                            if (is_string($it)) {
                                                $out[] = [
                                                    'name'       => (string) $it,
                                                    'variation'  => '',
                                                    'qty'        => 1,
                                                    'priceMinor' => null,
                                                    'price'      => null,
                                                ];
                                                continue;
                                            }
                                            if (!is_array($it)) continue;

                                            $name = $it['name'] ?? ($it['title'] ?? 'Item');
                                            $qty = (int)($it['qty'] ?? $it['quantity'] ?? 1);
                                            if ($qty < 1) $qty = 1;

                                            // Enhanced variation resolution, supports nested keys and arrays
                                            $resolveVar = function ($row) {
                                                $keys = [
                                                    'variations', 'variation', 'optionLabel', 'variant', 'dose', 'strength', 'option',
                                                    'meta.variations', 'meta.variation', 'meta.optionLabel', 'meta.variant', 'meta.dose', 'meta.strength', 'meta.option',
                                                ];
                                                foreach ($keys as $k) {
                                                    $v = data_get($row, $k);
                                                    if ($v !== null && $v !== '') {
                                                        if (is_array($v)) {
                                                            if (array_key_exists('label', $v)) return (string) $v['label'];
                                                            if (array_key_exists('value', $v)) return (string) $v['value'];
                                                            $flat = [];
                                                            foreach ($v as $vv) {
                                                                if (is_array($vv)) {
                                                                    if (isset($vv['label'])) $flat[] = (string) $vv['label'];
                                                                    elseif (isset($vv['value'])) $flat[] = (string) $vv['value'];
                                                                } else {
                                                                    $flat[] = (string) $vv;
                                                                }
                                                            }
                                                            $j = trim(implode(' ', array_filter($flat, fn($s) => $s !== '')));
                                                            if ($j !== '') return $j;
                                                            continue;
                                                        }
                                                        return (string) $v;
                                                    }
                                                }
                                                if (is_array($row['options'] ?? null)) {
                                                    $parts = [];
                                                    foreach ($row['options'] as $op) {
                                                        if (is_array($op)) $parts[] = $op['label'] ?? $op['value'] ?? null;
                                                    }
                                                    $j = trim(implode(' ', array_filter(array_map('strval', array_filter($parts)))));
                                                    if ($j !== '') return $j;
                                                }
                                                if (is_array($row['attributes'] ?? null)) {
                                                    $parts = [];
                                                    foreach ($row['attributes'] as $op) {
                                                        if (is_array($op)) $parts[] = $op['label'] ?? $op['value'] ?? null;
                                                    }
                                                    $j = trim(implode(' ', array_filter(array_map('strval', array_filter($parts)))));
                                                    if ($j !== '') return $j;
                                                }
                                                return '';
                                            };
                                            $variation = $resolveVar($it);
                                            if (($variation === '' || $variation === null) && $__itemsCount === 1) {
                                                $metaRoot = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                                $variation = data_get($metaRoot, 'selectedProduct.variations')
                                                    ?? data_get($metaRoot, 'selected_product.variations')
                                                    ?? data_get($metaRoot, 'selectedProduct.variation')
                                                    ?? data_get($metaRoot, 'selected_product.variation')
                                                    ?? data_get($metaRoot, 'selectedProduct.optionLabel')
                                                    ?? data_get($metaRoot, 'selected_product.optionLabel')
                                                    ?? data_get($metaRoot, 'selectedProduct.variant')
                                                    ?? data_get($metaRoot, 'selected_product.variant')
                                                    ?? data_get($metaRoot, 'selectedProduct.dose')
                                                    ?? data_get($metaRoot, 'selected_product.dose')
                                                    ?? data_get($metaRoot, 'selectedProduct.strength')
                                                    ?? data_get($metaRoot, 'selected_product.strength')
                                                    ?? data_get($metaRoot, 'variant')
                                                    ?? data_get($metaRoot, 'dose')
                                                    ?? data_get($metaRoot, 'strength')
                                                    ?? data_get($metaRoot, 'variation')
                                                    ?? data_get($metaRoot, 'option')
                                                    ?? '';
                                                if (is_array($variation)) {
                                                    // normalize array/assoc to string
                                                    $variation = is_string($variation['label'] ?? null) ? $variation['label']
                                                        : (is_string($variation['value'] ?? null) ? $variation['value'] : trim(implode(' ', array_map('strval', $variation))));
                                                }
                                            }

                                            // Helper to parse a money string like "£24.99", "24.99", "24", "24,99" into minor units
                                            $parseMoneyToMinor = function ($value) {
                                                if ($value === null || $value === '') return null;
                                                if (is_int($value)) return $value; // assume already in minor
                                                if (is_float($value)) return (int) round($value * 100);
                                                if (is_string($value)) {
                                                    $s = trim($value);
                                                    // remove currency symbols and spaces
                                                    $s = preg_replace('/[^\d\.\,\-]/', '', $s);
                                                    // convert comma decimal to dot if needed
                                                    if (strpos($s, ',') !== false && strpos($s, '.') === false) {
                                                        $s = str_replace(',', '.', $s);
                                                    } else {
                                                        $s = str_replace(',', '', $s);
                                                    }
                                                    if ($s === '' || !is_numeric($s)) return null;
                                                    return (int) round(((float) $s) * 100);
                                                }
                                                return null;
                                            };

                                            // Try common minor-unit keys first
                                            $minorCandidates = [
                                                // common line totals
                                                'lineTotalMinor', 'line_total_minor', 'line_total_pennies', 'lineTotalPennies',
                                                // generic totals
                                                'totalMinor', 'total_minor', 'totalPennies', 'total_pennies',
                                                'amountMinor', 'amount_minor',
                                                'subtotalMinor', 'subtotal_minor',
                                                // explicit price minor keys
                                                'priceMinor', 'price_minor', 'priceInMinor', 'priceInPence', 'price_in_minor', 'price_in_pence',
                                                // unit minors that need multiplying by qty
                                                'unitMinor', 'unit_minor', 'unitPriceMinor', 'unit_price_minor', 'unitPricePennies', 'unit_price_pennies',
                                                // other variations we have seen
                                                'minor', 'pennies', 'value_minor', 'valueMinor',
                                            ];
                                            $unitMinor = null;
                                            $priceMinor = null;
                                            foreach ($minorCandidates as $key) {
                                                if (array_key_exists($key, $it) && $it[$key] !== null && $it[$key] !== '') {
                                                    $val = $it[$key];
                                                    // unit* keys are per-unit prices
                                                    if (in_array($key, ['unitMinor','unit_minor','unitPriceMinor','unit_price_minor'], true)) {
                                                        $unitMinor = (int) $val;
                                                    } else {
                                                        $priceMinor = (int) $val;
                                                        break;
                                                    }
                                                }
                                            }
                                            if ($priceMinor === null && $unitMinor !== null) {
                                                $priceMinor = (int) $unitMinor * $qty;
                                            }

                                            // If still null, try major-unit keys and strings
                                            if ($priceMinor === null) {
                                                $majorCandidates = [
                                                    // line totals first
                                                    'lineTotal', 'line_total', 'linePrice', 'line_price', 'line_total_price',
                                                    // generic totals
                                                    'total', 'amount', 'subtotal',
                                                    // price values
                                                    'price', 'cost',
                                                    // unit prices that must be multiplied
                                                    'unitPrice', 'unit_price', 'unitCost', 'unit_cost',
                                                ];
                                                $unitMajor = null;
                                                foreach ($majorCandidates as $key) {
                                                    if (array_key_exists($key, $it) && $it[$key] !== null && $it[$key] !== '') {
                                                        if (in_array($key, ['unitPrice','unit_price','unitCost','unit_cost'], true)) {
                                                            $unitMajor = $parseMoneyToMinor($it[$key]);
                                                        } else {
                                                            $parsed = $parseMoneyToMinor($it[$key]);
                                                            if ($parsed !== null) { $priceMinor = $parsed; break; }
                                                        }
                                                    }
                                                }
                                                if ($priceMinor === null && $unitMajor !== null) {
                                                    $priceMinor = (int) $unitMajor * $qty;
                                                }
                                            }

                                            // Final fallback: look for nested money fields
                                            if ($priceMinor === null) {
                                                $maybe = data_get($it, 'money.totalMinor')
                                                     ?? data_get($it, 'money.amountMinor')
                                                     ?? data_get($it, 'money.subtotalMinor')
                                                     ?? data_get($it, 'money.lineTotalMinor')
                                                     ?? data_get($it, 'pricing.totalMinor')
                                                     ?? data_get($it, 'pricing.amountMinor')
                                                     ?? data_get($it, 'pricing.subtotalMinor')
                                                     ?? data_get($it, 'price.minor')
                                                     ?? data_get($it, 'total.minor')
                                                     ?? data_get($it, 'subtotal.minor')
                                                     ?? data_get($it, 'price.pennies')
                                                     ?? data_get($it, 'total.pennies')
                                                     ?? data_get($it, 'subtotal.pennies');
                                                if ($priceMinor === null && is_numeric($maybe)) {
                                                    $priceMinor = (int) $maybe;
                                                }
                                                // If only a major nested value exists, parse and multiply if unit price
                                                if ($priceMinor === null) {
                                                    $maybeMajor = data_get($it, 'money.total')
                                                               ?? data_get($it, 'pricing.total')
                                                               ?? data_get($it, 'price.value')
                                                               ?? data_get($it, 'total.value')
                                                               ?? data_get($it, 'subtotal.value');
                                                    $unitMaybeMajor = data_get($it, 'money.unit')
                                                                  ?? data_get($it, 'pricing.unit')
                                                                  ?? data_get($it, 'price.unit');
                                                    $parsed = $parseMoneyToMinor($maybeMajor);
                                                    if ($parsed !== null) $priceMinor = $parsed;
                                                    if ($priceMinor === null) {
                                                        $unitParsed = $parseMoneyToMinor($unitMaybeMajor);
                                                        if ($unitParsed !== null) $priceMinor = (int) $unitParsed * $qty;
                                                    }
                                                }
                                            }

                                            // Allow string numeric values for totalMinor/unitMinor
                                            if ($priceMinor === null && array_key_exists('totalMinor', $it) && $it['totalMinor'] !== null && $it['totalMinor'] !== '') {
                                                $priceMinor = (int) $it['totalMinor'];
                                            }

                                            // As a very last resort, if we still don't have a per-line price, but the item has an 'amountMinor'
                                            // or 'amount' key that looks like the per-line price, try those:
                                            if ($priceMinor === null) {
                                                if (array_key_exists('amountMinor', $it) && $it['amountMinor'] !== null && $it['amountMinor'] !== '') {
                                                    $priceMinor = (int) $it['amountMinor'] * $qty;
                                                } elseif (array_key_exists('amount', $it) && $it['amount'] !== null && $it['amount'] !== '') {
                                                    $maybe = $parseMoneyToMinor($it['amount']);
                                                    if ($maybe !== null) $priceMinor = (int) $maybe * $qty;
                                                }
                                            }

                                            if ($priceMinor === null && $unitMinor !== null) {
                                                $priceMinor = (int) $unitMinor * $qty;
                                            }

                                            // FINAL SINGLE-ITEM FALLBACK: if no per-line price could be derived, but the order has a total and there is exactly one item, use the order total
                                            if ($priceMinor === null && $__itemsCount === 1) {
                                                $orderTotalMinor = data_get($record, 'meta.totalMinor')
                                                    ?? data_get($record, 'meta.amountMinor')
                                                    ?? data_get($record, 'meta.total_minor')
                                                    ?? data_get($record, 'meta.amount_minor');
                                                if (is_numeric($orderTotalMinor)) {
                                                    $priceMinor = (int) $orderTotalMinor;
                                                }
                                            }

                                            $displayPrice = (is_numeric($priceMinor) ? ('£' . number_format(((int) $priceMinor) / 100, 2)) : '—');

                                            $out[] = [
                                                'name'           => (string) $name,
                                                'variation'      => (string) $variation,
                                                'qty'            => $qty,
                                                'priceMinor'     => $priceMinor,
                                                'price'          => $priceMinor, // alias retained for compatibility
                                                'priceFormatted' => $displayPrice,
                                            ];
                                        }
                                        return $out;
                                    })
                                    ->schema([
                                        Grid::make(12)->schema([
                                            TextEntry::make('name')
                                                ->label('Product')
                                                ->columnSpan(6),

                                            TextEntry::make('variation')
                                                ->label('Variation')
                                                ->formatStateUsing(fn ($state) => $state ?: '—')
                                                ->columnSpan(3),

                                            TextEntry::make('qty')
                                                ->label('Qty')
                                                ->formatStateUsing(fn ($state) => (string) $state)
                                                ->columnSpan(1),

                                            TextEntry::make('priceFormatted')
                                                ->label('Price')
                                                ->columnSpan(2)
                                                ->formatStateUsing(fn ($state) => (string) $state)
                                                ->extraAttributes(['class' => 'text-right whitespace-nowrap']),
                                        ]),
                                    ])
                                    ->columnSpanFull(),
                                Grid::make(12)
                                    ->columnSpanFull()
                                    ->schema([
                                        TextEntry::make('products_total_label')
                                            ->hiddenLabel()
                                            ->default('Total')
                                            ->columnSpan(10)
                                            ->extraAttributes(['class' => 'text-right font-medium']),
                                        TextEntry::make('products_total_minor')
                                            ->label('') // no header over value cell
                                            ->hiddenLabel()
                                            ->columnSpan(2)
                                            ->getStateUsing(function ($record) {
                                                if (! $record) {
                                                    return 0;
                                                }
                                                return (int) ($record->products_total_minor ?? 0);
                                            })
                                            ->formatStateUsing(fn ($state) => '£' . number_format(((int) $state) / 100, 2))
                                            ->placeholder('£0.00')
                                            ->extraAttributes(['class' => 'text-right tabular-nums']),
                                    ]),
                            ]),

                        // Consultation QA snapshot (RAF only — rendered via Blade)
                        Section::make('Assessment Answers')
                            ->collapsible()
                            ->collapsed(false)
                            ->schema([
                                ViewEntry::make('consultation_qa')
                                    ->label(false)
                                    ->getStateUsing(function ($record) {
                                        if (! $record) {
                                            return [];
                                        }
                                        // First try formsQA from the PendingOrder meta
                                        $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                        $forms = data_get($meta, 'formsQA', []);

                                        // If empty, fall back to the real Order row by reference
                                        if (empty($forms)) {
                                            try {
                                                $order = Order::where('reference', $record->reference)->first();
                                                if ($order) {
                                                    $ometa = is_array($order->meta) ? $order->meta : (json_decode($order->meta ?? '[]', true) ?: []);
                                                    $forms = data_get($ometa, 'formsQA', []);
                                                }
                                            } catch (Throwable $e) {
                                                // ignore
                                            }
                                        }

                                        return $forms;
                                    })
                                    ->view('filament.pending-orders.consultation-qa')
                                    ->columnSpanFull(),
                            ]),
                    ])
                    ->extraModalFooterActions([
                        Action::make('emailPatient')
                            ->label('Email Patient')
                            ->icon('heroicon-o-envelope')
                            ->color('info')
                            ->modalHeading('Email patient')
                            ->modalSubmitActionLabel('Send email')
                            ->fillForm(function ($record): array {
                                $meta = is_array($record?->meta)
                                    ? $record->meta
                                    : (json_decode($record?->meta ?? '[]', true) ?: []);

                                $firstName = trim((string) (
                                    data_get($meta, 'firstName')
                                    ?: data_get($meta, 'first_name')
                                    ?: data_get($meta, 'patient.firstName')
                                    ?: data_get($meta, 'patient.first_name')
                                    ?: optional($record?->user)->first_name
                                    ?: ''
                                ));

                                $reference = trim((string) ($record?->reference ?? ''));

                                return [
                                    'to' => static::patientEmailForPending($record),
                                    'subject' => $reference !== ''
                                        ? "Pharmacy Express – Order {$reference}"
                                        : 'Pharmacy Express',
                                    'message' => 'Dear '.($firstName !== '' ? $firstName : 'Patient').",\n\n\n\nKind regards,\nPharmacy Express",
                                ];
                            })
                            ->form([
                                Select::make('template_id')
                                    ->label('Email template')
                                    ->placeholder('Start with a blank email')
                                    ->options(fn (): array => PatientEmailTemplate::query()
                                        ->orderBy('name')
                                        ->pluck('name', 'id')
                                        ->all())
                                    ->live()
                                    ->afterStateUpdated(function ($state, \Filament\Schemas\Components\Utilities\Set $set, $record): void {
                                        if (! $state) {
                                            return;
                                        }

                                        $template = PatientEmailTemplate::query()->find($state);
                                        if (! $template) {
                                            return;
                                        }

                                        $set('subject', static::renderPatientEmailTemplate($template->subject, $record));
                                        $set('message', static::renderPatientEmailTemplate($template->message, $record));
                                    })
                                    ->helperText('Templates can be created from Notifications → Email Templates.'),
                                TextInput::make('to')
                                    ->label('Patient email')
                                    ->email()
                                    ->required()
                                    ->maxLength(254),
                                TextInput::make('subject')
                                    ->required()
                                    ->maxLength(200),
                                Textarea::make('message')
                                    ->rows(10)
                                    ->required()
                                    ->maxLength(10000),
                            ])
                            ->action(function (array $data, $record, Action $action): void {
                                $email = trim((string) ($data['to'] ?? ''));
                                $subject = trim(static::renderPatientEmailTemplate((string) ($data['subject'] ?? ''), $record));
                                $body = trim(static::renderPatientEmailTemplate((string) ($data['message'] ?? ''), $record));

                                if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                                    Notification::make()
                                        ->title('Enter a valid patient email address')
                                        ->danger()
                                        ->send();
                                    return;
                                }

                                if ($subject === '' || $body === '') {
                                    Notification::make()
                                        ->title('Subject and message are required')
                                        ->danger()
                                        ->send();
                                    return;
                                }

                                try {
                                    $fromAddress = config('mail.from.address') ?: 'info@pharmacy-express.co.uk';
                                    $fromName = config('mail.from.name') ?: 'Pharmacy Express';

                                    Mail::raw($body, function ($message) use ($email, $subject, $fromAddress, $fromName) {
                                        $message->from($fromAddress, $fromName)
                                            ->to($email)
                                            ->subject($subject);
                                    });
                                } catch (Throwable $e) {
                                    report($e);

                                    Notification::make()
                                        ->title('Could not send patient email')
                                        ->body(Str::limit($e->getMessage(), 180))
                                        ->danger()
                                        ->send();

                                    return;
                                }

                                try {
                                    static::appendPatientEmailToAdminNotes($record, $email, $subject, $body);
                                    $record->refresh();
                                    $action->getLivewire()->dispatch('$refresh');
                                    $action->getLivewire()->dispatch('refreshTable');
                                } catch (Throwable $e) {
                                    report($e);

                                    Notification::make()
                                        ->title('Patient email sent, but the admin note could not be saved')
                                        ->body('Email sent to '.$email.'. Do not resend it; add the note manually instead.')
                                        ->warning()
                                        ->send();

                                    return;
                                }

                                Notification::make()
                                    ->title('Patient email sent')
                                    ->body('Email sent to '.$email.' and added to Admin Notes')
                                    ->success()
                                    ->send();
                            }),
                        Action::make('set_priority')
                            ->label('Priority')
                            ->icon('heroicon-o-flag')
                            ->color('warning')
                            ->modalHeading('Set patient priority')
                            ->form([
                                Select::make('priority')
                                    ->options([
                                        'red' => 'Red',
                                        'yellow' => 'Yellow',
                                        'green' => 'Green',
                                    ])
                                    ->required()
                                    ->default(function (\App\Models\PendingOrder $record) {
                                        $u = optional($record->user);
                                        return $u?->priority ?: 'green';
                                    })
    
                            ])
                            ->action(function (\App\Models\PendingOrder $record, \Filament\Actions\Action $action, array $data) {
                                $prio = $data['priority'] ?? null;

                                if (!in_array($prio, ['red','yellow','green'], true)) {
                                    \Filament\Notifications\Notification::make()
                                        ->danger()
                                        ->title('Choose a valid priority')
                                        ->send();
                                    return;
                                }

                                // Persist on the patient
                                try {
                                    if ($record->user) {
                                        $record->user->forceFill(['priority' => $prio])->save();
                                    }
                                } catch (\Throwable $e) {
                                    // ignore
                                }

                                // Also copy onto this pending order so the UI reflects immediately
                                try {
                                    $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                    $meta['priority'] = $prio;
                                    $record->forceFill(['meta' => $meta])->save();
                                } catch (\Throwable $e) {
                                    // ignore
                                }

                                \Filament\Notifications\Notification::make()
                                    ->success()
                                    ->title('Priority updated')
                                    ->send();

                                // Refresh the table/modal
                                $action->getLivewire()->dispatch('$refresh');
                                $action->getLivewire()->dispatch('refreshTable');
                            }),
                        Action::make('setScrVerified')
                            ->label('SCR Verified')
                            ->color('gray')
                            ->icon('heroicon-o-check-badge')
                            ->visible(function ($record) {
                                if (static::isWeightManagementReorder($record)) {
                                    return true;
                                }

                                try {
                                    $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                    $slug = data_get($meta, 'service_slug')
                                        ?? data_get($meta, 'service.slug')
                                        ?? data_get($meta, 'consultation.service_slug');
                                    if (!is_string($slug) || strtolower($slug) !== 'weight-management') return false;

                                    $rawType = strtolower((string) (data_get($meta, 'type') ?? data_get($meta, 'mode') ?? data_get($meta, 'flow') ?? ''));
                                    $path    = strtolower((string) (data_get($meta, 'path') ?? data_get($meta, 'source_url') ?? data_get($meta, 'referer') ?? ''));
                                    $ref     = strtoupper((string) ($record->reference ?? ''));

                                    $isReorder = in_array($rawType, ['reorder','repeat','re-order','repeat-order'], true)
                                        || str_contains($path, '/reorder')
                                        || preg_match('/^PTC[A-Z]*R\d{6}$/', $ref);
                                    $isNew = ($rawType === 'new') || preg_match('/^PTC[A-Z]*N\d{6}$/', $ref);

                                    return $isNew && !$isReorder;
                                } catch (\Throwable $e) { return false; }
                            })
                            ->requiresConfirmation(fn ($record): bool => static::isWeightManagementReorder($record))
                            ->modalHeading(fn ($record): ?string => static::isWeightManagementReorder($record) ? 'Confirm repeat SCR check' : null)
                            ->modalDescription(fn ($record): ?string => static::isWeightManagementReorder($record)
                                ? 'Confirm that you’ve checked this patient’s Summary Care Record for this order.'
                                : null)
                            ->modalSubmitActionLabel(fn ($record): ?string => static::isWeightManagementReorder($record) ? 'Record check' : null)
                            ->form(fn ($record): array => static::isWeightManagementReorder($record) ? [] : [
                        Select::make('value')
                            ->label('Set SCR status')
                            ->options([
                                'yes' => 'Yes',
                                'no'  => 'No',
                            ])
                            ->required()
                            ->default(function ($record) {
                                $norm = function ($v) {
                                    if (in_array($v, [true, 1, '1', 'true', 'yes', 'YES', 'Yes'], true)) return 'yes';
                                    if (in_array($v, [false, 0, '0', 'false', 'no', 'NO', 'No'], true)) return 'no';
                                    return null;
                                };

                                // 1) Pending order meta
                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                $v = $norm(data_get($meta, 'scr_verified'));
                                if ($v !== null) return $v;

                                // 2) User meta
                                try {
                                    $u = $record->user ?? null;
                                    if ($u) {
                                        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'meta')) {
                                            $um = is_array($u->meta) ? $u->meta : (json_decode($u->meta ?? '[]', true) ?: []);
                                            $uv = $norm(data_get($um, 'scr_verified'));
                                            if ($uv !== null) return $uv;
                                        }
                                        // 3) User flat column
                                        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'scr_verified')) {
                                            $flat = $norm($u->scr_verified ?? null);
                                            if ($flat !== null) return $flat;
                                        }
                                    }
                                } catch (\Throwable $e) {}

                                // 4) Linked order by reference
                                try {
                                    $ord = \App\Models\Order::where('reference', $record->reference)->latest()->first();
                                    if ($ord) {
                                        $om = is_array($ord->meta) ? $ord->meta : (json_decode($ord->meta ?? '[]', true) ?: []);
                                        $ov = $norm(data_get($om, 'scr_verified'));
                                        if ($ov !== null) return $ov;
                                    }
                                } catch (\Throwable $e) {}

                                return null; // no preselection
                            })
                            ])
                            ->action(function (PendingOrder $record, Action $action, array $data) {
                                if (static::isWeightManagementReorder($record)) {
                                    static::recordRepeatScrVerification($record);

                                    return;
                                }

                                $setYes = ($data['value'] ?? null) === 'yes';

                                // Update on PendingOrder
                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                data_set($meta, 'scr_verified', $setYes);
                                if ($setYes) {
                                    data_set($meta, 'scr_verified_at', now()->toIso8601String());
                                } else {
                                    data_forget($meta, 'scr_verified_at');
                                }
                                $record->meta = $meta;
                                $record->save();
                                
                                // propagate to all of this patient's orders and pending orders
                                try {
                                    $userId = $record->user_id ?? null;
                                    if ($userId) {
                                        $flag   = 'scr_verified';   // change to 'id_verified' inside the ID action
                                        $setYes = ($data['value'] ?? null) === 'yes';
                                        $ts     = now()->toIso8601String();

                                        // Update all PendingOrders for this user
                                        \App\Models\PendingOrder::query()
                                            ->where('user_id', $userId)
                                            ->chunkById(200, function ($rows) use ($flag, $setYes, $ts) {
                                                foreach ($rows as $row) {
                                                    $m = is_array($row->meta) ? $row->meta : (json_decode($row->meta ?? '[]', true) ?: []);
                                                    data_set($m, $flag, $setYes);
                                                    if ($setYes) {
                                                        data_set($m, "{$flag}_at", $ts);
                                                    } else {
                                                        data_forget($m, "{$flag}_at");
                                                    }
                                                    $row->meta = $m;
                                                    $row->save();
                                                }
                                            });

                                        // Update all Orders for this user
                                        \App\Models\Order::query()
                                            ->where('user_id', $userId)
                                            ->chunkById(200, function ($rows) use ($flag, $setYes, $ts) {
                                                foreach ($rows as $row) {
                                                    $m = is_array($row->meta) ? $row->meta : (json_decode($row->meta ?? '[]', true) ?: []);
                                                    data_set($m, $flag, $setYes);
                                                    if ($setYes) {
                                                        data_set($m, "{$flag}_at", $ts);
                                                    } else {
                                                        data_forget($m, "{$flag}_at");
                                                    }
                                                    $row->meta = $m;
                                                    $row->save();
                                                }
                                            });
                                    }
                                } catch (\Throwable $e) {
                                    // keep UX smooth
                                }

                                // Mirror to the corresponding Order, if found by reference
                                try {
                                    $order = \App\Models\Order::where('reference', $record->reference)->latest()->first();
                                    if ($order) {
                                        $om = is_array($order->meta) ? $order->meta : (json_decode($order->meta ?? '[]', true) ?: []);
                                        data_set($om, 'scr_verified', $setYes);
                                        if ($setYes) {
                                            data_set($om, 'scr_verified_at', now()->toIso8601String());
                                        } else {
                                            data_forget($om, 'scr_verified_at');
                                        }
                                        $order->meta = $om;
                                        $order->save();
                                    }
                                } catch (\Throwable $e) {
                                    // swallow to keep UX smooth
                                }

                                // Persist on patient profile so future orders auto-populate
                                try {
                                    $user = $record->user ?? null;
                                    if ($user) {
                                        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'meta')) {
                                            $um = is_array($user->meta) ? $user->meta : (json_decode($user->meta ?? '[]', true) ?: []);
                                            data_set($um, 'scr_verified', $setYes);
                                            if ($setYes) {
                                                data_set($um, 'scr_verified_at', now()->toIso8601String());
                                            } else {
                                                data_forget($um, 'scr_verified_at');
                                            }
                                            $user->meta = $um;
                                            $user->save();
                                        } elseif (\Illuminate\Support\Facades\Schema::hasColumn('users', 'scr_verified')) {
                                            $user->scr_verified = $setYes ? 1 : 0;
                                            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'scr_verified_at')) {
                                                $user->scr_verified_at = $setYes ? now() : null;
                                            }
                                            $user->save();
                                        }
                                    }
                                } catch (\Throwable $e) {
                                    // swallow
                                }

                                $action->success();
                                $action->getLivewire()->dispatch('$refresh');
                                $action->getLivewire()->dispatch('refreshTable');
                            }),
                        Action::make('setIdVerified')
                            ->label('ID Verified')
                            ->color('gray')
                            ->icon('heroicon-o-identification')
                            ->visible(function ($record) {
                                try {
                                    $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                    $slug = data_get($meta, 'service_slug')
                                        ?? data_get($meta, 'service.slug')
                                        ?? data_get($meta, 'consultation.service_slug');
                                    if (!is_string($slug) || strtolower($slug) !== 'weight-management') return false;

                                    $rawType = strtolower((string) (data_get($meta, 'type') ?? data_get($meta, 'mode') ?? data_get($meta, 'flow') ?? ''));
                                    $path    = strtolower((string) (data_get($meta, 'path') ?? data_get($meta, 'source_url') ?? data_get($meta, 'referer') ?? ''));
                                    $ref     = strtoupper((string) ($record->reference ?? ''));

                                    $isReorder = in_array($rawType, ['reorder','repeat','re-order','repeat-order'], true)
                                        || str_contains($path, '/reorder')
                                        || preg_match('/^PTC[A-Z]*R\d{6}$/', $ref);
                                    $isNew = ($rawType === 'new') || preg_match('/^PTC[A-Z]*N\d{6}$/', $ref);

                                    return $isNew && !$isReorder;
                                } catch (\Throwable $e) { return false; }
                            })
                            ->form([
                                Select::make('value')
                                    ->label('Set ID status')
                                    ->options([
                                        'yes' => 'Yes',
                                        'no'  => 'No',
                                    ])
                                    ->required()
                                    ->default(function ($record) {
                                        $norm = function ($v) {
                                            if (in_array($v, [true, 1, '1', 'true', 'yes', 'YES', 'Yes'], true)) return 'yes';
                                            if (in_array($v, [false, 0, '0', 'false', 'no', 'NO', 'No'], true)) return 'no';
                                            return null;
                                        };

                                        // 1 pending order meta
                                        $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                        $v = $norm(data_get($meta, 'id_verified'));
                                        if ($v !== null) return $v;

                                        // 2 attached user
                                        try {
                                            $u = $record->user ?? null;
                                            if ($u) {
                                                if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'meta')) {
                                                    $um = is_array($u->meta) ? $u->meta : (json_decode($u->meta ?? '[]', true) ?: []);
                                                    $uv = $norm(data_get($um, 'id_verified'));
                                                    if ($uv !== null) return $uv;
                                                }
                                                if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'id_verified')) {
                                                    $flat = $norm($u->id_verified ?? null);
                                                    if ($flat !== null) return $flat;
                                                }
                                            }
                                        } catch (\Throwable $e) {}

                                        // 3 resolve user by email in meta
                                        try {
                                            $email = null;
                                            foreach (['email','patient.email','customer.email','contact.email'] as $k) {
                                                $email = $email ?: data_get($meta, $k);
                                            }
                                            if (is_string($email) && trim($email) !== '') {
                                                $guess = \App\Models\User::where('email', trim($email))->first();
                                                if ($guess) {
                                                    if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'meta')) {
                                                        $gm = is_array($guess->meta) ? $guess->meta : (json_decode($guess->meta ?? '[]', true) ?: []);
                                                        $gv = $norm(data_get($gm, 'id_verified'));
                                                        if ($gv !== null) return $gv;
                                                    }
                                                    if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'id_verified')) {
                                                        $flat = $norm($guess->id_verified ?? null);
                                                        if ($flat !== null) return $flat;
                                                    }
                                                }
                                            }
                                        } catch (\Throwable $e) {}

                                        // 4 linked order by reference
                                        try {
                                            $ord = \App\Models\Order::where('reference', $record->reference)->latest()->first();
                                            if ($ord) {
                                                $om = is_array($ord->meta) ? $ord->meta : (json_decode($ord->meta ?? '[]', true) ?: []);
                                                $ov = $norm(data_get($om, 'id_verified'));
                                                if ($ov !== null) return $ov;
                                            }
                                        } catch (\Throwable $e) {}

                                        return null;
                                    }),
                            ])
                            ->action(function (\App\Models\PendingOrder $record, \Filament\Actions\Action $action, array $data) {
                                $setYes = ($data['value'] ?? null) === 'yes';

                                // pending order
                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                data_set($meta, 'id_verified', $setYes);
                                if ($setYes) {
                                    data_set($meta, 'id_verified_at', now()->toIso8601String());
                                } else {
                                    data_forget($meta, 'id_verified_at');
                                }
                                $record->meta = $meta;
                                $record->save();

                                // propagate to all of this patient's orders and pending orders by user_id
                                try {
                                    $userId = $record->user_id ?? null;
                                    if ($userId) {
                                        $flag   = 'id_verified';
                                        $setYes = ($data['value'] ?? null) === 'yes';
                                        $ts     = now()->toIso8601String();

                                        \App\Models\PendingOrder::query()
                                            ->where('user_id', $userId)
                                            ->chunkById(200, function ($rows) use ($flag, $setYes, $ts) {
                                                foreach ($rows as $row) {
                                                    $m = is_array($row->meta) ? $row->meta : (json_decode($row->meta ?? '[]', true) ?: []);
                                                    data_set($m, $flag, $setYes);
                                                    if ($setYes) data_set($m, "{$flag}_at", $ts); else data_forget($m, "{$flag}_at");
                                                    $row->meta = $m;
                                                    $row->save();
                                                }
                                            });

                                        \App\Models\Order::query()
                                            ->where('user_id', $userId)
                                            ->chunkById(200, function ($rows) use ($flag, $setYes, $ts) {
                                                foreach ($rows as $row) {
                                                    $m = is_array($row->meta) ? $row->meta : (json_decode($row->meta ?? '[]', true) ?: []);
                                                    data_set($m, $flag, $setYes);
                                                    if ($setYes) data_set($m, "{$flag}_at", $ts); else data_forget($m, "{$flag}_at");
                                                    $row->meta = $m;
                                                    $row->save();
                                                }
                                            });
                                    }
                                } catch (\Throwable $e) {}

                                // also propagate by email for records without user_id
                                try {
                                    $metaForEmail = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                    $email = data_get($metaForEmail, 'email')
                                        ?? data_get($metaForEmail, 'patient.email')
                                        ?? data_get($metaForEmail, 'customer.email')
                                        ?? data_get($metaForEmail, 'contact.email')
                                        ?? optional($record->user)->email;

                                    if (is_string($email) && trim($email) !== '') {
                                        $email = trim($email);
                                        $flag   = 'id_verified';
                                        $setYes = ($data['value'] ?? null) === 'yes';
                                        $ts     = now()->toIso8601String();

                                        \App\Models\PendingOrder::query()
                                            ->where(function ($q) use ($email) {
                                                $q->where('email', $email)
                                                ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.email')) = ?", [$email])
                                                ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.patient.email')) = ?", [$email])
                                                ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.customer.email')) = ?", [$email])
                                                ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.contact.email')) = ?", [$email]);
                                            })
                                            ->chunkById(200, function ($rows) use ($flag, $setYes, $ts) {
                                                foreach ($rows as $row) {
                                                    $m = is_array($row->meta) ? $row->meta : (json_decode($row->meta ?? '[]', true) ?: []);
                                                    data_set($m, $flag, $setYes);
                                                    if ($setYes) data_set($m, "{$flag}_at", $ts); else data_forget($m, "{$flag}_at");
                                                    $row->meta = $m;
                                                    $row->save();
                                                }
                                            });

                                        \App\Models\Order::query()
                                            ->where(function ($q) use ($email) {
                                                $q->where('email', $email)
                                                ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.email')) = ?", [$email])
                                                ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.patient.email')) = ?", [$email])
                                                ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.customer.email')) = ?", [$email])
                                                ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.contact.email')) = ?", [$email]);
                                            })
                                            ->chunkById(200, function ($rows) use ($flag, $setYes, $ts) {
                                                foreach ($rows as $row) {
                                                    $m = is_array($row->meta) ? $row->meta : (json_decode($row->meta ?? '[]', true) ?: []);
                                                    data_set($m, $flag, $setYes);
                                                    if ($setYes) data_set($m, "{$flag}_at", $ts); else data_forget($m, "{$flag}_at");
                                                    $row->meta = $m;
                                                    $row->save();
                                                }
                                            });
                                    }
                                } catch (\Throwable $e) {}

                                // order mirror by reference
                                try {
                                    $order = \App\Models\Order::where('reference', $record->reference)->latest()->first();
                                    if ($order) {
                                        $om = is_array($order->meta) ? $order->meta : (json_decode($order->meta ?? '[]', true) ?: []);
                                        data_set($om, 'id_verified', $setYes);
                                        if ($setYes) {
                                            data_set($om, 'id_verified_at', now()->toIso8601String());
                                        } else {
                                            data_forget($om, 'id_verified_at');
                                        }
                                        $order->meta = $om;
                                        $order->save();
                                    }
                                } catch (\Throwable $e) {}

                                // persist on patient profile
                                try {
                                    $user = $record->user ?? null;
                                    if ($user) {
                                        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'meta')) {
                                            $um = is_array($user->meta) ? $user->meta : (json_decode($user->meta ?? '[]', true) ?: []);
                                            data_set($um, 'id_verified', $setYes);
                                            if ($setYes) {
                                                data_set($um, 'id_verified_at', now()->toIso8601String());
                                            } else {
                                                data_forget($um, 'id_verified_at');
                                            }
                                            $user->meta = $um;
                                            $user->save();
                                        } elseif (\Illuminate\Support\Facades\Schema::hasColumn('users', 'id_verified')) {
                                            $user->id_verified = $setYes ? 1 : 0;
                                            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'id_verified_at')) {
                                                $user->id_verified_at = $setYes ? now() : null;
                                            }
                                            $user->save();
                                        }
                                    }
                                } catch (\Throwable $e) {}

                                $action->success();
                                $action->getLivewire()->dispatch('$refresh');
                                $action->getLivewire()->dispatch('refreshTable');
                            }),
                        Action::make('approve')
                            ->label('Approve')
                            ->color('success')
                            ->icon('heroicon-o-check')
                            ->action(function (PendingOrder $record, Action $action) {
                                // Gate approval for Weight Management NEW orders: require both SCR and ID choices
                                try {
                                    /** @var \App\Models\PendingOrder $record */
                                    $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);

                                    $slug = data_get($meta, 'service_slug')
                                        ?? data_get($meta, 'service.slug')
                                        ?? data_get($meta, 'consultation.service_slug');

                                    $rawType = strtolower((string) (data_get($meta, 'type') ?? data_get($meta, 'mode') ?? data_get($meta, 'flow') ?? ''));
                                    $path    = strtolower((string) (data_get($meta, 'path') ?? data_get($meta, 'source_url') ?? data_get($meta, 'referer') ?? ''));
                                    $ref     = strtoupper((string) ($record->reference ?? ''));

                                    $isReorder = in_array($rawType, ['reorder','repeat','re-order','repeat-order'], true)
                                        || str_contains($path, '/reorder')
                                        || preg_match('/^PTC[A-Z]*R\d{6}$/', $ref);
                                    $isNew = ($rawType === 'new') || preg_match('/^PTC[A-Z]*N\d{6}$/', $ref);

                                    if (is_string($slug) && strtolower($slug) === 'weight-management' && $isNew && !$isReorder) {
                                        $norm = function ($v) {
                                            if (in_array($v, [true, 1, '1', 'true', 'yes', 'YES', 'Yes'], true)) return 'yes';
                                            if (in_array($v, [false, 0, '0', 'false', 'no', 'NO', 'No'], true)) return 'no';
                                            return null;
                                        };

                                        // Resolve SCR
                                        $scr = $norm(data_get($meta, 'scr_verified'));
                                        if ($scr === null) {
                                            try {
                                                $ord = \App\Models\Order::where('reference', $record->reference)->latest()->first();
                                                if ($ord) {
                                                    $om = is_array($ord->meta) ? $ord->meta : (json_decode($ord->meta ?? '[]', true) ?: []);
                                                    $scr = $norm(data_get($om, 'scr_verified'));
                                                }
                                            } catch (\Throwable $e) { /* ignore */ }
                                        }
                                        if ($scr === null && $record->user) {
                                            try {
                                                if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'meta')) {
                                                    $um = is_array($record->user->meta) ? $record->user->meta : (json_decode($record->user->meta ?? '[]', true) ?: []);
                                                    $scr = $norm(data_get($um, 'scr_verified'));
                                                }
                                                if ($scr === null && \Illuminate\Support\Facades\Schema::hasColumn('users', 'scr_verified')) {
                                                    $scr = $norm($record->user->scr_verified ?? null);
                                                }
                                            } catch (\Throwable $e) { /* ignore */ }
                                        }

                                        // Resolve ID
                                        $idv = $norm(data_get($meta, 'id_verified'));
                                        if ($idv === null) {
                                            try {
                                                $ord2 = \App\Models\Order::where('reference', $record->reference)->latest()->first();
                                                if ($ord2) {
                                                    $om2 = is_array($ord2->meta) ? $ord2->meta : (json_decode($ord2->meta ?? '[]', true) ?: []);
                                                    $idv = $norm(data_get($om2, 'id_verified'));
                                                }
                                            } catch (\Throwable $e) { /* ignore */ }
                                        }
                                        if ($idv === null && $record->user) {
                                            try {
                                                if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'meta')) {
                                                    $um2 = is_array($record->user->meta) ? $record->user->meta : (json_decode($record->user->meta ?? '[]', true) ?: []);
                                                    $idv = $norm(data_get($um2, 'id_verified'));
                                                }
                                                if ($idv === null && \Illuminate\Support\Facades\Schema::hasColumn('users', 'id_verified')) {
                                                    $idv = $norm($record->user->id_verified ?? null);
                                                }
                                            } catch (\Throwable $e) { /* ignore */ }
                                        }

                                        $missing = [];
                                        if ($scr === null) $missing[] = 'SCR Verified';
                                        if ($idv === null) $missing[] = 'ID Verified';

                                        if (!empty($missing)) {
                                            \Filament\Notifications\Notification::make()
                                                ->danger()
                                                ->title('Please choose Yes or No for ' . implode(' and ', $missing) . ' before approving this order.')
                                                ->send();
                                            try { $action->getLivewire()->dispatch('$refresh'); $action->getLivewire()->dispatch('refreshTable'); } catch (\Throwable $e) {}
                                            return; // stop approval
                                        }
                                    }
                                } catch (\Throwable $e) {
                                    \Filament\Notifications\Notification::make()
                                        ->danger()
                                        ->title('Verification check failed')
                                        ->body('Could not confirm SCR or ID selection. Please choose Yes or No and try again.')
                                        ->send();
                                    try { $action->getLivewire()->dispatch('$refresh'); $action->getLivewire()->dispatch('refreshTable'); } catch (\Throwable $ex) {}
                                    return;
                                }

                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                data_set($meta, 'approved_at', now()->toISOString());
                                $record->status = 'approved';
                                $record->meta = $meta;
                                $record->booking_status = 'approved';
                                $record->save();
                                // Also sync the real Order by reference so the frontend reflects the change
                                try {
                                    $order = Order::where('reference', $record->reference)->first();
                                    if ($order) {
                                        $orderMeta = is_array($order->meta) ? $order->meta : (json_decode($order->meta ?? '[]', true) ?: []);
                                        // carry approved_at into order meta as well
                                        data_set($orderMeta, 'approved_at', now()->toISOString());

                                        $order->forceFill([
                                            'status'         => 'approved',
                                            'booking_status' => 'approved',
                                            'approved_at'    => now(),
                                            'meta'           => $orderMeta,
                                        ])->save();
                                    }
                                } catch (Throwable $e) {
                                    // swallow to avoid breaking the UI; consider logging if needed
                                }
                                // Email the patient that the order is approved once
                                try {
                                    $metaForEmail = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                    if (!data_get($metaForEmail, 'emailed.order_approved_at')) {
                                        // Find the related Order row
                                        $orderForEmail = \App\Models\Order::where('reference', $record->reference)->latest()->first();

                                        // Resolve recipient email from Order first, then meta, then user
                                        $orderMetaArr = [];
                                        if ($orderForEmail) {
                                            $orderMetaArr = is_array($orderForEmail->meta) ? $orderForEmail->meta : (json_decode($orderForEmail->meta ?? '[]', true) ?: []);
                                        }

                                        $to = $orderForEmail->email
                                            ?? data_get($orderMetaArr, 'customer.email')
                                            ?? data_get($metaForEmail, 'email')
                                            ?? data_get($metaForEmail, 'customer.email')
                                            ?? optional($record->user)->email;

                                        if ($to && $orderForEmail) {
                                            Mail::to($to)->send(new OrderApprovedMail($orderForEmail));

                                            // Flag on both PendingOrder and Order to prevent duplicate sends
                                            data_set($metaForEmail, 'emailed.order_approved_at', now()->toIso8601String());
                                            $record->meta = $metaForEmail;
                                            $record->save();

                                            $om = $orderMetaArr;
                                            data_set($om, 'emailed.order_approved_at', now()->toIso8601String());
                                            $orderForEmail->meta = $om;
                                            $orderForEmail->save();
                                        }
                                    }
                                } catch (Throwable $e) {
                                    // swallow
                                }
                                // After syncing the Order, approve or create the matching appointment so it only shows once approved
                                try {
                                    $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);

                                    // Extract appointment window from meta
                                    $start = data_get($meta, 'appointment_start_at')
                                        ?? data_get($meta, 'appointment.start_at')
                                        ?? data_get($meta, 'appointment_at')
                                        ?? data_get($meta, 'booking.start_at');

                                    $end = data_get($meta, 'appointment_end_at')
                                        ?? data_get($meta, 'appointment.end_at')
                                        ?? data_get($meta, 'booking.end_at');

                                    // Build candidate service slugs
                                    $serviceCandidates = [];
                                    $sid = data_get($meta, 'consultation_session_id')
                                        ?? data_get($meta, 'consultation.sessionId');
                                    if ($sid) {
                                        $slug = DB::table('consultation_sessions')
                                            ->where('id', $sid)
                                            ->value('service_slug');
                                        if (is_string($slug) && $slug !== '') {
                                            $serviceCandidates[] = $slug;
                                        }
                                    }
                                    foreach (['service_slug','service','serviceName','title','treatment'] as $k) {
                                        $v = data_get($meta, $k);
                                        if (is_string($v) && $v !== '') {
                                            $serviceCandidates[] = \Illuminate\Support\Str::slug($v);
                                        }
                                    }
                                    $serviceCandidates = array_values(array_unique(array_filter($serviceCandidates)));

                                    $startAt = null;
                                    $endAt = null;
                                    try { if ($start) { $startAt = Carbon::parse($start); } } catch (Throwable $e) { $startAt = null; }
                                    try { if ($end)   { $endAt   = Carbon::parse($end);   } } catch (Throwable $e) { $endAt = null; }

                                    // First try a direct match via order_reference if the column exists
                                    $updatedAny = false;
                                    if (DBSchema::hasColumn('appointments', 'order_reference')) {
                                        $rows = DB::table('appointments')->where('order_reference', $record->reference)->get();
                                        if ($rows->count() > 0) {
                                            $update = [];
                                            if (DBSchema::hasColumn('appointments', 'status'))         $update['status'] = 'approved';
                                            if (DBSchema::hasColumn('appointments', 'booking_status')) $update['booking_status'] = 'approved';
                                            if (DBSchema::hasColumn('appointments', 'is_visible'))     $update['is_visible'] = 1;
                                            if (DBSchema::hasColumn('appointments', 'visible'))        $update['visible'] = 1;
                                            if (DBSchema::hasColumn('appointments', 'updated_at'))     $update['updated_at'] = now();

                                            DB::table('appointments')->where('order_reference', $record->reference)->update($update);
                                            $updatedAny = true;
                                        }
                                    }

                                    // Otherwise, match by service and near start time
                                    if (!$updatedAny && !empty($serviceCandidates) && $startAt) {
                                        $q = DB::table('appointments')->whereIn('service', $serviceCandidates);
                                        // Match a 30-minute window to be resilient to seconds
                                        $q->whereBetween('start_at', [
                                            $startAt->copy()->subMinutes(30),
                                            $startAt->copy()->addMinutes(30),
                                        ]);
                                        $rows = $q->get();
                                        if ($rows->count() > 0) {
                                            $update = [];
                                            if (DBSchema::hasColumn('appointments', 'status'))         $update['status'] = 'approved';
                                            if (DBSchema::hasColumn('appointments', 'booking_status')) $update['booking_status'] = 'approved';
                                            if (DBSchema::hasColumn('appointments', 'is_visible'))     $update['is_visible'] = 1;
                                            if (DBSchema::hasColumn('appointments', 'visible'))        $update['visible'] = 1;
                                            if (DBSchema::hasColumn('appointments', 'order_reference')) $update['order_reference'] = $record->reference;
                                            if (DBSchema::hasColumn('appointments', 'user_id') && isset($record->user_id)) $update['user_id'] = $record->user_id;
                                            if (DBSchema::hasColumn('appointments', 'updated_at'))     $update['updated_at'] = now();

                                            DB::table('appointments')
                                                ->whereIn('service', $serviceCandidates)
                                                ->whereBetween('start_at', [
                                                    $startAt->copy()->subMinutes(30),
                                                    $startAt->copy()->addMinutes(30),
                                                ])
                                                ->update($update);
                                            $updatedAny = true;
                                        }
                                    }

                                    // If nothing matched, create a row so it appears only post-approval
                                    if (!$updatedAny && ($startAt || !empty($serviceCandidates))) {
                                        $insert = [];
                                        $insert['service']  = $serviceCandidates[0] ?? (\Illuminate\Support\Str::slug((string) (data_get($meta, 'service') ?? data_get($meta, 'serviceName') ?? data_get($meta, 'title') ?? data_get($meta, 'treatment') ?? 'service')));
                                        if ($startAt) $insert['start_at'] = $startAt->toDateTimeString();
                                        if ($endAt)   $insert['end_at']   = $endAt->toDateTimeString();
                                        if (DBSchema::hasColumn('appointments', 'status'))         $insert['status'] = 'approved';
                                        if (DBSchema::hasColumn('appointments', 'booking_status')) $insert['booking_status'] = 'approved';
                                        if (DBSchema::hasColumn('appointments', 'is_visible'))     $insert['is_visible'] = 1;
                                        if (DBSchema::hasColumn('appointments', 'visible'))        $insert['visible'] = 1;
                                        if (DBSchema::hasColumn('appointments', 'order_reference')) $insert['order_reference'] = $record->reference;
                                        if (DBSchema::hasColumn('appointments', 'user_id') && isset($record->user_id)) $insert['user_id'] = $record->user_id;
                                        if (DBSchema::hasColumn('appointments', 'created_at'))     $insert['created_at'] = now();
                                        if (DBSchema::hasColumn('appointments', 'updated_at'))     $insert['updated_at'] = now();

                                        DB::table('appointments')->insert($insert);
                                    }
                                } catch (Throwable $e) {
                                    // swallow
                                }
                                $action->success();
                                $action->getLivewire()->dispatch('$refresh');
                                $action->getLivewire()->dispatch('refreshTable');
                                return redirect(ListPendingOrders::getUrl());
                            }),
                        Action::make('reject_and_refund')
                            ->label('Reject and refund')
                            ->color('danger')
                            ->icon('heroicon-o-banknotes')
                            ->visible(fn (PendingOrder $record): bool => static::isPaidRyftPending($record))
                            ->modalHeading('Reject and refund order')
                            ->modalDescription('This will submit a full refund to Ryft before rejecting the order.')
                            ->modalSubmitActionLabel('Reject and refund')
                            ->schema([
                                Textarea::make('rejection_note')->label('Rejection Note')->rows(4)->required()->columnSpanFull(),
                            ])
                            ->action(function (PendingOrder $record, array $data): void {
                                $note = trim((string) ($data['rejection_note'] ?? ''));
                                try {
                                    $refund = static::refundRyftPayment($record, $note);
                                    static::rejectAfterRefund($record, $note, $refund);
                                    Notification::make()->success()->title('Order rejected and Ryft refund submitted')->send();
                                } catch (\Throwable $e) {
                                    Notification::make()->danger()->title('Order was not rejected')->body($e->getMessage())->send();
                                }
                            }),
                        Action::make('reject')
                            ->label('Reject')
                            ->color('danger')
                            ->icon('heroicon-o-x-mark')
                            ->modalHeading('Reject Order')
                            ->modalDescription('Please provide a reason. This note will be saved with the order.')
                            ->modalSubmitActionLabel('Reject')
                            ->requiresConfirmation(false)
                            ->schema([
                                Textarea::make('rejection_note')
                                    ->label('Rejection Note')
                                    ->rows(4)
                                    ->required()
                                    ->columnSpanFull(),
                            ])
                            ->action(function (PendingOrder $record, array $data, Action $action) {
                                $note = trim((string)($data['rejection_note'] ?? ''));
                                $refund = null;

                                $timestamp = now()->format('d-m-Y H:i');
                                $noteLine = $timestamp . ': ' . ($note !== '' ? $note : 'Rejected');

                                // Load & update meta with note + timestamp (de-duplicate identical lines)
                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                $existing = (string) (data_get($meta, 'rejection_notes', '') ?? '');
                                $lines = preg_split("/\r\n|\n|\r/", $existing, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                                if (!in_array($noteLine, $lines, true)) {
                                    $lines[] = $noteLine;
                                }
                                data_set($meta, 'rejection_notes', implode("\n", $lines));
                                data_set($meta, 'rejected_at', now()->toISOString());
                                if ($refund !== null) {
                                    data_set($meta, 'ryft.refund_id', $refund['refund_id']);
                                    data_set($meta, 'ryft.refund_status', $refund['status']);
                                    data_set($meta, 'ryft.refund_requested_at', now()->toISOString());
                                }
                                $record->meta = $meta;

                                // Ensure the order leaves Pending view and shows in Rejected
                                $record->status = 'rejected';
                                $record->booking_status = 'rejected';

                                if ($refund !== null) {
                                    $record->payment_status = $refund['status'] === 'succeeded'
                                        ? 'refunded'
                                        : 'refund_pending';
                                }

                                $record->save();

                                // Also sync the real Order by reference so the frontend reflects the change
                                try {
                                    $order = Order::where('reference', $record->reference)->first();
                                    if ($order) {
                                        $orderMeta = is_array($order->meta) ? $order->meta : (json_decode($order->meta ?? '[]', true) ?: []);

                                        // Append the same rejection note and timestamps into the Order meta (de-duplicate identical lines)
                                        $existingOrderNotes = (string) (data_get($orderMeta, 'rejection_notes', '') ?? '');
                                        $orderLines = preg_split("/\r\n|\n|\r/", $existingOrderNotes, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                                        $orderNoteLine = $noteLine; // same line as in PendingOrder meta
                                        if (!in_array($orderNoteLine, $orderLines, true)) {
                                            $orderLines[] = $orderNoteLine;
                                        }
                                        data_set($orderMeta, 'rejection_notes', implode("\n", $orderLines));
                                        data_set($orderMeta, 'rejected_at', now()->toISOString());
                                        if ($refund !== null) {
                                            data_set($orderMeta, 'ryft.refund_id', $refund['refund_id']);
                                            data_set($orderMeta, 'ryft.refund_status', $refund['status']);
                                            data_set($orderMeta, 'ryft.refund_requested_at', now()->toISOString());
                                        }

                                        $newPayment = $refund !== null
                                            ? ($refund['status'] === 'succeeded' ? 'refunded' : 'refund_pending')
                                            : $order->payment_status;

                                        $order->forceFill([
                                            'status'         => 'rejected',
                                            'booking_status' => 'rejected',
                                            'payment_status' => $newPayment,
                                            'meta'           => $orderMeta,
                                        ])->save();
                                    }
                                } catch (Throwable $e) {
                                    // swallow to avoid breaking the UI; consider logging if needed
                                }

                                // On rejection, remove or hide any matching appointment so it disappears from the list
                                // On rejection, mark any matching appointment as rejected (don't delete)
                                try {
                                    $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);

                                    $start = data_get($meta, 'appointment_start_at')
                                        ?? data_get($meta, 'appointment.start_at')
                                        ?? data_get($meta, 'appointment_at')
                                        ?? data_get($meta, 'booking.start_at');

                                    // Build candidate service slugs
                                    $serviceCandidates = [];
                                    $sid = data_get($meta, 'consultation_session_id')
                                        ?? data_get($meta, 'consultation.sessionId');
                                    if ($sid) {
                                        $slug = DB::table('consultation_sessions')
                                            ->where('id', $sid)
                                            ->value('service_slug');
                                        if (is_string($slug) && $slug !== '') {
                                            $serviceCandidates[] = $slug;
                                        }
                                    }
                                    foreach (['service_slug','service','serviceName','title','treatment'] as $k) {
                                        $v = data_get($meta, $k);
                                        if (is_string($v) && $v !== '') {
                                            $serviceCandidates[] = \Illuminate\Support\Str::slug($v);
                                        }
                                    }
                                    $serviceCandidates = array_values(array_unique(array_filter($serviceCandidates)));

                                    $startAt = null;
                                    try { if ($start) { $startAt = Carbon::parse($start); } } catch (Throwable $e) { $startAt = null; }

                                    // Build update payload
                                    $update = [];
                                    if (DBSchema::hasColumn('appointments', 'status'))         $update['status'] = 'rejected';
                                    if (DBSchema::hasColumn('appointments', 'booking_status')) $update['booking_status'] = 'rejected';
                                    if (DBSchema::hasColumn('appointments', 'is_visible'))     $update['is_visible'] = 1; // keep visible so you can see it’s rejected
                                    if (DBSchema::hasColumn('appointments', 'visible'))        $update['visible'] = 1;
                                    if (DBSchema::hasColumn('appointments', 'updated_at'))     $update['updated_at'] = now();

                                    $updatedAny = false;

                                    // Prefer a direct match via order_reference if present
                                    if (DBSchema::hasColumn('appointments', 'order_reference')) {
                                        $affected = DB::table('appointments')
                                            ->where('order_reference', $record->reference)
                                            ->update($update);
                                        $updatedAny = $affected > 0;
                                    }

                                    // Otherwise match by service and near start time
                                    if (!$updatedAny && !empty($serviceCandidates) && $startAt) {
                                        $payload = $update;
                                        if (DBSchema::hasColumn('appointments', 'order_reference')) {
                                            $payload['order_reference'] = $record->reference;
                                        }

                                        DB::table('appointments')
                                            ->whereIn('service', $serviceCandidates)
                                            ->whereBetween('start_at', [
                                                $startAt->copy()->subMinutes(30),
                                                $startAt->copy()->addMinutes(30),
                                            ])
                                            ->update($payload);
                                    }
                                } catch (Throwable $e) {
                                    // swallow
                                }

                                $action->success();
                                $action->getLivewire()->dispatch('$refresh');
                                $action->getLivewire()->dispatch('refreshTable');

                                return redirect(ListPendingOrders::getUrl());
                            }),
                            Action::make('addAdminNote')
                                ->label('Add Admin Note')
                                ->color('primary')
                                ->icon('heroicon-o-document-check')
                                ->form([
                                    Textarea::make('new_note')
                                        ->label('Add New Note')
                                        ->hiddenLabel()
                                        ->rows(4)
                                        ->columnSpanFull()
                                        ->extraAttributes(['id' => 'new_admin_note_textarea']),
                                    Placeholder::make('dictate_toolbar_new_note')
                                        ->hiddenLabel()
                                        ->label(false)
                                        ->content(function () {
                                            return new \Illuminate\Support\HtmlString(<<<'HTMLX'
                                    <div
                                        class="flex items-center gap-3 mt-2"
                                        wire:ignore
                                        wire:ignore.self
                                        x-data="{
                                            listening:false, rec:null, userStopped:false, status:'Mic off',

                                            root(){ return $el.closest('[data-dialog]') || $el.closest('.fi-modal') || document },
                                            ta(){
                                                return this.root().querySelector('textarea#new_admin_note_textarea')
                                                    || this.root().querySelector('textarea[name=&quot;data[new_note]&quot;]')
                                                    || this.root().querySelector('textarea[name=&quot;new_note&quot;], textarea[name$=&quot;[new_note]&quot;]')
                                                    || this.root().querySelector('textarea');
                                            },
                                            push(txt){
                                                const el=this.ta(); if(!el){ this.status='Textarea not found'; return }
                                                const chunk=String(txt||'').trim(); if(!chunk) return
                                                const space = el.value && !/\\s$/.test(el.value) ? ' ' : ''
                                                el.value += space + chunk
                                                el.dispatchEvent(new Event('input', {bubbles:true}))
                                                el.dispatchEvent(new Event('change', {bubbles:true}))
                                            },
                                            async ensurePerm(){
                                                try{ const s=await navigator.mediaDevices.getUserMedia({audio:true}); (s.getTracks?.()||[]).forEach(t=>t.stop()); return true }
                                                catch(e){ this.status='Mic blocked'; return false }
                                            },
                                            start(){
                                                const SR = window.SpeechRecognition || window.webkitSpeechRecognition
                                                if(!SR){ this.status='Not supported'; return }
                                                this.userStopped=false
                                                this.rec=new SR(); this.rec.lang='en-GB'; this.rec.continuous=true; this.rec.interimResults=true
                                                this.rec.onresult = e => {
                                                    let fin='', tmp=''
                                                    for(let i=e.resultIndex;i<e.results.length;i++){
                                                        const r=e.results[i]
                                                        if(r.isFinal) fin += r[0].transcript
                                                        else tmp += r[0].transcript
                                                    }
                                                    if(fin) this.push(fin)
                                                    this.status = this.listening ? ('Listening… ' + tmp.trim()) : 'Mic off'
                                                }
                                                this.rec.onstart = ()=>{ this.listening=true; this.status='Listening…' }
                                                this.rec.onerror = e=>{ this.status='Error ' + (e?.error ?? '') }
                                                this.rec.onend   = ()=>{
                                                    this.listening=false; this.status='Mic off'
                                                    if(!this.userStopped){ try{ this.rec.start() }catch(_){} }
                                                }
                                                try{ this.rec.start() }catch(_){ this.status='Start failed' }
                                            },
                                            async toggle(){
                                                if(!this.listening){
                                                    if(await this.ensurePerm()) this.start()
                                                }else{
                                                    this.userStopped=true
                                                    try{ this.rec?.stop() }catch(_){}
                                                    this.listening=false; this.status='Mic off'
                                                }
                                            }
                                        }"
                                        >
                                        <button
                                            type="button"
                                            class="inline-flex items-center gap-3 px-3 py-1.5 rounded-md text-sm font-medium
                                                bg-green-600/20 hover:bg-green-600/30 transition"
                                            x-bind:class="{ 'bg-red-600/20 hover:bg-red-600/30': listening }"
                                            x-on:click="toggle()"
                                        >
                                            <!-- mic icon -->
                                            <svg x-show="!listening" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
                                                class="w-4 h-4" fill="currentColor" aria-hidden="true">
                                                <path d="M12 14a4 4 0 0 0 4-4V7a4 4 0 1 0-8 0v3a4 4 0 0 0 4 4Zm-7-4a1 1 0 0 1 2 0 5 5 0 1 0 10 0 1 1 0 1 1 2 0 7 7 0 0 1-6 6.93V20h3a1 1 0 1 1 0 2H10a1 1 0 1 1 0-2h3v-3.07A7 7 0 0 1 5 10Z"/>
                                            </svg>

                                            <!-- stop icon -->
                                            <svg x-show="listening" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
                                                class="w-4 h-4" fill="currentColor" aria-hidden="true">
                                                <path d="M6 6h12v12H6z"/>
                                            </svg>

                                            <!-- labels -->
                                            <span x-show="!listening">Start dictation</span>
                                            <span x-show="listening">Stop dictation</span>
                                        </button>

                                        <!-- status (spaced away from button) -->
                                        <span class="inline-flex items-center gap-2 text-xs opacity-80 ml-3">
                                            <span class="inline-block w-2 h-2 rounded-full bg-gray-400"
                                                x-bind:class="listening ? 'bg-emerald-400 animate-pulse' : 'bg-gray-400'"></span>

                                            <span x-text="status"></span>
                                        </span>
                                        </div>
                                    HTMLX);
                                        })
                                        ->columnSpanFull(),
                                    
                            ])
                            ->action(function (PendingOrder $record, array $data, Action $action) {
                                $newNote = trim($data['new_note'] ?? '');
                                if ($newNote === '') {
                                    return;
                                }
                                $toAppend = AdminNoteFormatter::format($newNote);
                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                $existing = data_get($meta, 'admin_notes', '');
                                data_set($meta, 'admin_notes', AdminNoteFormatter::append($existing, $toAppend));
                                $record->meta = $meta;
                                $record->save();
                                $record->refresh();
                                $action->getLivewire()->dispatch('$refresh');
                                $action->getLivewire()->dispatch('refreshTable');
                                $action->success();
                            }),
                        Action::make('clearAdminNotes')
                            ->label('Clear Admin Notes')
                            ->color('warning')
                            ->icon('heroicon-o-trash')
                            ->requiresConfirmation()
                            ->action(function (PendingOrder $record, Action $action) {
                                $meta = $record->meta ?? [];
                                if (is_array($meta)) {
                                    unset($meta['admin_notes']);
                                }
                                $record->meta = $meta;
                                $record->save();
                                $record->refresh();
                                $action->getLivewire()->dispatch('$refresh');
                                $action->getLivewire()->dispatch('refreshTable');
                                $action->success();
                            }),
                            
                        Action::make('createAppointment')
                            ->label('Create Appointment')
                            ->button()
                            ->color('success')
                            ->icon('heroicon-o-calendar')
                            ->modalHeading('Create appointment')
                            ->modalSubmitActionLabel('Create appointment')
                            ->form([
                                \Filament\Forms\Components\DatePicker::make('appointment_date')
                                    ->label('Appointment date')
                                    ->native(false)
                                    ->required()
                                    ->live()
                                    ->default(null)
                                    ->afterStateUpdated(function ($state, \Filament\Schemas\Components\Utilities\Set $set): void {
                                        $set('appointment_time', null);
                                    }),

                                \Filament\Forms\Components\Select::make('appointment_time')
                                    ->label('Appointment time')
                                    ->native(false)
                                    ->searchable()
                                    ->required()
                                    ->options(function (\Filament\Schemas\Components\Utilities\Get $get): array {
                                        $date = is_string($get('appointment_date')) ? trim($get('appointment_date')) : '';

                                        if ($date === '') {
                                            return [];
                                        }

                                        try {
                                            $dayStartUtc = Carbon::parse($date, 'Europe/London')->startOfDay()->utc()->format('Y-m-d H:i:s');
                                            $dayEndUtc = Carbon::parse($date, 'Europe/London')->endOfDay()->utc()->format('Y-m-d H:i:s');
                                        } catch (Throwable $e) {
                                            return [];
                                        }

                                        $bookedTimes = [];

                                        try {
                                            $appointments = Appointment::query()
                                                ->whereBetween('start_at', [$dayStartUtc, $dayEndUtc])
                                                ->where(function (Builder $query): void {
                                                    $query->whereNull('status')
                                                        ->orWhere('status', '')
                                                        ->orWhereIn('status', ['pending', 'booked', 'approved', 'waiting']);
                                                })
                                                ->get(['start_at']);

                                            foreach ($appointments as $appointment) {
                                                if (! $appointment->start_at) {
                                                    continue;
                                                }

                                                try {
                                                    $bookedTimes[] = Carbon::parse($appointment->getRawOriginal('start_at') ?: $appointment->start_at, 'UTC')
                                                        ->timezone('Europe/London')
                                                        ->format('H:i');
                                                } catch (Throwable $e) {
                                                    //
                                                }
                                            }
                                        } catch (Throwable $e) {
                                            $bookedTimes = [];
                                        }

                                        $bookedTimes = array_values(array_unique($bookedTimes));
                                        $options = [];

                                        try {
                                            $cursor = Carbon::createFromFormat('Y-m-d H:i', $date . ' 09:00', 'Europe/London');
                                            $end = Carbon::createFromFormat('Y-m-d H:i', $date . ' 18:00', 'Europe/London');

                                            while ($cursor->lte($end)) {
                                                $time = $cursor->format('H:i');

                                                if (! in_array($time, $bookedTimes, true)) {
                                                    $options[$time] = $time;
                                                }

                                                $cursor->addMinutes(15);
                                            }
                                        } catch (Throwable $e) {
                                            return [];
                                        }

                                        return $options;
                                    })
                                    ->placeholder('Select a date first'),
                            ])
                           ->action(function ($record, array $data): void {
                                try {
                                    $meta = is_array($record->meta)
                                        ? $record->meta
                                        : (json_decode($record->meta ?? '[]', true) ?: []);

                                    $reference = trim((string) ($record->reference ?? ''));

                                    if ($reference === '') {
                                        Notification::make()
                                            ->danger()
                                            ->title('Could not create appointment')
                                            ->body('This order does not have a reference.')
                                            ->send();

                                        return;
                                    }

                                    $order = Order::query()
                                        ->where('reference', $reference)
                                        ->orderByDesc('id')
                                        ->first();

                                    $existing = Appointment::query()
                                        ->where(function (Builder $query) use ($reference, $order): void {
                                            $query->where('order_reference', $reference);

                                            if ($order) {
                                                $query->orWhere('order_id', $order->id);
                                            }
                                        })
                                        ->where(function (Builder $query): void {
                                            $query->whereNull('status')
                                                ->orWhere('status', '')
                                                ->orWhereIn('status', ['pending', 'booked', 'approved', 'waiting']);
                                        })
                                        ->orderByDesc('id')
                                        ->first();

                                    $wasRescheduled = (bool) $existing;
                                    $oldStart = $existing?->start_at;
                                    $appointment = $existing ?: new Appointment();

                                    $appointmentDate = is_string($data['appointment_date'] ?? null) ? trim((string) $data['appointment_date']) : '';
                                    $appointmentTime = is_string($data['appointment_time'] ?? null) ? trim((string) $data['appointment_time']) : '';

                                    if ($appointmentDate === '' || $appointmentTime === '') {
                                        Notification::make()
                                            ->danger()
                                            ->title('Appointment date and time are required')
                                            ->send();

                                        return;
                                    }

                                    $start = Carbon::createFromFormat('Y-m-d H:i', $appointmentDate . ' ' . $appointmentTime, 'Europe/London')
                                        ->setTimezone('UTC');

                                    $end = $start->copy()->addMinutes(20);

                                    $email = $record->email
                                        ?? $order?->email
                                        ?? data_get($meta, 'email')
                                        ?? data_get($meta, 'patient.email')
                                        ?? data_get($meta, 'customer.email');

                                    $firstName = $record->first_name
                                        ?? $order?->first_name
                                        ?? data_get($meta, 'firstName')
                                        ?? data_get($meta, 'first_name')
                                        ?? data_get($meta, 'patient.first_name')
                                        ?? data_get($meta, 'customer.first_name');

                                    $lastName = $record->last_name
                                        ?? $order?->last_name
                                        ?? data_get($meta, 'lastName')
                                        ?? data_get($meta, 'last_name')
                                        ?? data_get($meta, 'patient.last_name')
                                        ?? data_get($meta, 'customer.last_name');

                                    $service = data_get($meta, 'service')
                                        ?? data_get($meta, 'service.name')
                                        ?? $appointment->service
                                        ?? 'Weight Management';

                                    $serviceSlug = data_get($meta, 'service_slug')
                                        ?? data_get($meta, 'service.slug')
                                        ?? $appointment->service_slug
                                        ?? Str::slug((string) $service);

                                    if (DBSchema::hasColumn('appointments', 'order_id') && $order) {
                                        $appointment->order_id = $order->id;
                                    }

                                    if (DBSchema::hasColumn('appointments', 'order_reference')) {
                                        $appointment->order_reference = $reference;
                                    }

                                    if (DBSchema::hasColumn('appointments', 'start_at')) {
                                        $appointment->start_at = $start->format('Y-m-d H:i:s');
                                    }

                                    if (DBSchema::hasColumn('appointments', 'end_at')) {
                                        $appointment->end_at = $end->format('Y-m-d H:i:s');
                                    }

                                    if (DBSchema::hasColumn('appointments', 'status')) {
                                        $appointment->status = 'pending';
                                    }

                                    if (DBSchema::hasColumn('appointments', 'email') && $email) {
                                        $appointment->email = $email;
                                    }

                                    if (DBSchema::hasColumn('appointments', 'first_name') && $firstName) {
                                        $appointment->first_name = $firstName;
                                    }

                                    if (DBSchema::hasColumn('appointments', 'last_name') && $lastName) {
                                        $appointment->last_name = $lastName;
                                    }

                                    if (DBSchema::hasColumn('appointments', 'service') && $service) {
                                        $appointment->service = $service;
                                    }

                                    if (DBSchema::hasColumn('appointments', 'service_slug') && $serviceSlug) {
                                        $appointment->service_slug = $serviceSlug;
                                    }

                                    $appointment->save();

                                    $joinUrl = null;
                                    $startUrl = null;

                                    foreach (['zoom_join_url', 'zoom_patient_url', 'join_zoom_url'] as $col) {
                                        if (DBSchema::hasColumn('appointments', $col) && ! empty($appointment->{$col})) {
                                            $joinUrl = (string) $appointment->{$col};
                                            break;
                                        }
                                    }

                                    foreach (['zoom_start_url', 'zoom_host_url', 'host_zoom_url', 'zoom_url'] as $col) {
                                        if (DBSchema::hasColumn('appointments', $col) && ! empty($appointment->{$col})) {
                                            $startUrl = (string) $appointment->{$col};
                                            break;
                                        }
                                    }

                                    if (DBSchema::hasColumn('appointments', 'meta')) {
                                        $appointmentMeta = is_array($appointment->meta)
                                            ? $appointment->meta
                                            : (json_decode($appointment->meta ?? '[]', true) ?: []);

                                        $joinUrl = $joinUrl ?: data_get($appointmentMeta, 'zoom.join_url');
                                        $startUrl = $startUrl ?: data_get($appointmentMeta, 'zoom.start_url');
                                    }

                                    if (($joinUrl === null || $startUrl === null) && $order) {
                                        $orderMetaForZoom = is_array($order->meta)
                                            ? $order->meta
                                            : (json_decode($order->meta ?? '[]', true) ?: []);

                                        $joinUrl = $joinUrl ?: data_get($orderMetaForZoom, 'zoom.join_url');
                                        $startUrl = $startUrl ?: data_get($orderMetaForZoom, 'zoom.start_url');
                                    }

                                    if ((! $wasRescheduled || ! $joinUrl) && class_exists(\App\Services\ZoomMeetingService::class)) {
                                        try {
                                            $zoom = app(\App\Services\ZoomMeetingService::class);

                                            if (method_exists($zoom, 'createForAppointmentOnly')) {
                                                $zoomInfo = $zoom->createForAppointmentOnly($appointment);
                                            } else {
                                                $zoomInfo = $zoom->createForAppointment($appointment, $order);
                                            }

                                            if (is_array($zoomInfo)) {
                                                $joinUrl = ! empty($zoomInfo['join_url']) ? (string) $zoomInfo['join_url'] : $joinUrl;
                                                $startUrl = ! empty($zoomInfo['start_url']) ? (string) $zoomInfo['start_url'] : $startUrl;

                                                if ($startUrl) {
                                                    foreach (['zoom_start_url', 'zoom_host_url', 'host_zoom_url', 'zoom_url'] as $col) {
                                                        if (DBSchema::hasColumn('appointments', $col)) {
                                                            $appointment->{$col} = $startUrl;
                                                            break;
                                                        }
                                                    }
                                                }

                                                if ($joinUrl) {
                                                    foreach (['zoom_join_url', 'zoom_patient_url', 'join_zoom_url'] as $col) {
                                                        if (DBSchema::hasColumn('appointments', $col)) {
                                                            $appointment->{$col} = $joinUrl;
                                                            break;
                                                        }
                                                    }
                                                }

                                                if (DBSchema::hasColumn('appointments', 'meta')) {
                                                    $appointmentMeta = is_array($appointment->meta)
                                                        ? $appointment->meta
                                                        : (json_decode($appointment->meta ?? '[]', true) ?: []);

                                                    $appointmentMeta['zoom'] = array_replace($appointmentMeta['zoom'] ?? [], [
                                                        'meeting_id' => $zoomInfo['id'] ?? $zoomInfo['meeting_id'] ?? null,
                                                        'join_url' => $joinUrl,
                                                        'start_url' => $startUrl,
                                                        'saved_at' => now()->toIso8601String(),
                                                    ]);

                                                    $appointment->meta = $appointmentMeta;
                                                }

                                                if ($joinUrl || $startUrl) {
                                                    $appointment->save();
                                                }
                                            }
                                        } catch (Throwable $zoomError) {
                                            \Log::warning('pending_order.create_appointment.zoom_failed', [
                                                'pending_order_id' => $record->id ?? null,
                                                'reference' => $reference,
                                                'appointment_id' => $appointment->id ?? null,
                                                'error' => $zoomError->getMessage(),
                                            ]);
                                        }
                                    }

                                    $london = $start->copy()->timezone('Europe/London');

                                    foreach ([
                                        'appointment_at',
                                        'appointment_start_at',
                                        'appointment_start',
                                        'appointment_datetime',
                                        'appointmentDateTime',
                                    ] as $key) {
                                        $meta[$key] = $london->toIso8601String();
                                    }

                                    $meta['booking_date'] = $london->format('Y-m-d');
                                    $meta['booking_time'] = $london->format('H:i');
                                    $meta['consultation_date'] = $london->format('Y-m-d');
                                    $meta['consultation_time'] = $london->format('H:i');

                                    if ($joinUrl || $startUrl) {
                                        $meta['zoom'] = array_replace($meta['zoom'] ?? [], [
                                            'join_url' => $joinUrl,
                                            'start_url' => $startUrl,
                                            'saved_at' => now()->toIso8601String(),
                                        ]);
                                    }

                                    $record->meta = $meta;
                                    $record->save();

                                    if ($order) {
                                        $orderMeta = is_array($order->meta)
                                            ? $order->meta
                                            : (json_decode($order->meta ?? '[]', true) ?: []);

                                        foreach ([
                                            'appointment_at',
                                            'appointment_start_at',
                                            'appointment_start',
                                            'appointment_datetime',
                                            'appointmentDateTime',
                                            'booking_date',
                                            'booking_time',
                                            'consultation_date',
                                            'consultation_time',
                                        ] as $key) {
                                            $orderMeta[$key] = $meta[$key];
                                        }

                                        if ($joinUrl || $startUrl) {
                                            $orderMeta['zoom'] = array_replace($orderMeta['zoom'] ?? [], [
                                                'join_url' => $joinUrl,
                                                'start_url' => $startUrl,
                                                'saved_at' => now()->toIso8601String(),
                                            ]);
                                        }

                                        $order->meta = $orderMeta;
                                        $order->save();
                                    }

                                    if ($email) {
                                        $whenOld = $oldStart
                                            ? Carbon::parse($oldStart, 'UTC')->timezone('Europe/London')->format('d M Y, H:i')
                                            : null;

                                        $whenNew = $london->format('d M Y, H:i');

                                        $subject = $wasRescheduled
                                            ? 'Your Pharmacy Express appointment has been rescheduled'
                                            : 'Your Pharmacy Express appointment confirmation';

                                        $safeService = e((string) ($service ?: 'your service'));
                                        $safeWhenOld = $whenOld ? e($whenOld) : '';
                                        $safeWhenNew = e($whenNew);
                                        $safeJoinUrl = $joinUrl ? e($joinUrl) : '';

                                        $statusTitle = $wasRescheduled ? 'Appointment rescheduled' : 'Appointment booked';

                                        $statusIntro = $wasRescheduled
                                            ? 'Your appointment time has been updated by our pharmacy team.'
                                            : 'Your appointment has been confirmed by our pharmacy team.';

                                        $mainCopy = $wasRescheduled
                                            ? 'Your Pharmacy Express appointment for <strong style="color:#123f40;">' . $safeService . '</strong> has been rescheduled.'
                                            : 'Your Pharmacy Express appointment for <strong style="color:#123f40;">' . $safeService . '</strong> has been booked.';

                                        $detailsRows = $wasRescheduled
                                            ? '<tr>
                                                <td style="width:30px;vertical-align:top;padding:3px 12px 12px 0;font-family:Outfit,Arial,Helvetica,sans-serif;color:#10a88a;font-size:15px;font-weight:800;">1</td>
                                                <td style="padding:0 0 12px 0;font-family:Helvetica,Arial,sans-serif;font-size:15px;line-height:23px;color:#334155;">Previous time: <strong>' . $safeWhenOld . '</strong></td>
                                            </tr>
                                            <tr>
                                                <td style="width:30px;vertical-align:top;padding:3px 12px 12px 0;font-family:Outfit,Arial,Helvetica,sans-serif;color:#10a88a;font-size:15px;font-weight:800;">2</td>
                                                <td style="padding:0 0 12px 0;font-family:Helvetica,Arial,sans-serif;font-size:15px;line-height:23px;color:#334155;">New time: <strong>' . $safeWhenNew . '</strong></td>
                                            </tr>
                                            <tr>
                                                <td style="width:30px;vertical-align:top;padding:3px 12px 0 0;font-family:Outfit,Arial,Helvetica,sans-serif;color:#10a88a;font-size:15px;font-weight:800;">3</td>
                                                <td style="padding:0;font-family:Helvetica,Arial,sans-serif;font-size:15px;line-height:23px;color:#334155;">If this time is not suitable, please contact the pharmacy to rearrange.</td>
                                            </tr>'
                                            : '<tr>
                                                <td style="width:30px;vertical-align:top;padding:3px 12px 12px 0;font-family:Outfit,Arial,Helvetica,sans-serif;color:#10a88a;font-size:15px;font-weight:800;">1</td>
                                                <td style="padding:0 0 12px 0;font-family:Helvetica,Arial,sans-serif;font-size:15px;line-height:23px;color:#334155;">Service: <strong>' . $safeService . '</strong></td>
                                            </tr>
                                            <tr>
                                                <td style="width:30px;vertical-align:top;padding:3px 12px 12px 0;font-family:Outfit,Arial,Helvetica,sans-serif;color:#10a88a;font-size:15px;font-weight:800;">2</td>
                                                <td style="padding:0 0 12px 0;font-family:Helvetica,Arial,sans-serif;font-size:15px;line-height:23px;color:#334155;">When: <strong>' . $safeWhenNew . '</strong></td>
                                            </tr>
                                            <tr>
                                                <td style="width:30px;vertical-align:top;padding:3px 12px 0 0;font-family:Outfit,Arial,Helvetica,sans-serif;color:#10a88a;font-size:15px;font-weight:800;">3</td>
                                                <td style="padding:0;font-family:Helvetica,Arial,sans-serif;font-size:15px;line-height:23px;color:#334155;">If this is an online consultation, please join using the Zoom link below.</td>
                                            </tr>';

                                        $zoomHtml = $joinUrl
                                            ? '<tr>
                                                <td style="padding:0 34px 26px 34px;">
                                                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#123f40;">
                                                        <tr>
                                                            <td style="padding:22px 24px;">
                                                                <p style="margin:0 0 10px 0;font-family:Outfit,Arial,Helvetica,sans-serif;font-size:12px;letter-spacing:.18em;text-transform:uppercase;color:#10c7a4;font-weight:700;">Video consultation</p>
                                                                <p style="margin:0 0 14px 0;font-family:Helvetica,Arial,sans-serif;font-size:15px;line-height:23px;color:rgba(255,255,255,.78);">' .
                                                                    ($wasRescheduled
                                                                        ? '<strong>Your Zoom link remains the same. Please use the link previously sent to you to join your rescheduled appointment.</strong>'
                                                                        : 'Use the secure Zoom link below to join your appointment.'
                                                                    ) .
                                                                '</p>
                                                                <a href="' . $safeJoinUrl . '" style="display:inline-block;background:#10c7a4;color:#123f40;text-decoration:none;font-family:Helvetica,Arial,sans-serif;font-size:15px;font-weight:800;padding:13px 18px;">Join Zoom call</a>
                                                                <p style="margin:14px 0 0 0;font-family:Helvetica,Arial,sans-serif;font-size:12px;line-height:18px;color:rgba(255,255,255,.62);word-break:break-all;">' . $safeJoinUrl . '</p>
                                                            </td>
                                                        </tr>
                                                    </table>
                                                </td>
                                            </tr>'
                                            : '';

                                        $body = '<!doctype html>
                            <html>
                            <head>
                            <meta charset="utf-8">
                            <meta name="viewport" content="width=device-width, initial-scale=1">
                            <link rel="preconnect" href="https://fonts.googleapis.com">
                            <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
                            <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800&display=swap" rel="stylesheet">
                            <title>' . e($subject) . '</title>
                            </head>
                            <body style="margin:0;padding:0;background:#f6f6f4;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f6f6f4;margin:0;padding:32px 12px;">
                                <tr>
                                <td align="center">
                                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:640px;background:#ffffff;border:1px solid rgba(18,63,64,.14);">
                                    <tr>
                                        <td style="background:#123f40;padding:34px 34px 30px 34px;border-bottom:4px solid #10c7a4;">
                                        <p style="margin:0 0 14px 0;font-family:Outfit,Arial,Helvetica,sans-serif;font-size:12px;letter-spacing:.20em;text-transform:uppercase;color:#10c7a4;font-weight:700;">Pharmacy Express</p>
                                        <h1 style="margin:0;font-family:Helvetica,Arial,sans-serif;font-size:34px;line-height:38px;color:#ffffff;font-weight:800;letter-spacing:-.05em;">' . e($statusTitle) . '</h1>
                                        <p style="margin:14px 0 0 0;font-family:Helvetica,Arial,sans-serif;font-size:16px;line-height:24px;color:rgba(255,255,255,.72);">' . e($statusIntro) . '</p>
                                        </td>
                                    </tr>

                                    <tr>
                                        <td style="padding:34px 34px 10px 34px;">
                                        <p style="margin:0 0 18px 0;font-family:Helvetica,Arial,sans-serif;font-size:16px;line-height:25px;color:#111827;">Hello,</p>
                                        <p style="margin:0 0 22px 0;font-family:Helvetica,Arial,sans-serif;font-size:16px;line-height:25px;color:#111827;">' . $mainCopy . '</p>

                                        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f6f6f4;border:1px solid rgba(18,63,64,.14);margin:0 0 24px 0;">
                                            <tr>
                                            <td style="padding:22px 24px;">
                                                <p style="margin:0 0 14px 0;font-family:Outfit,Arial,Helvetica,sans-serif;font-size:12px;letter-spacing:.18em;text-transform:uppercase;color:#123f40;font-weight:700;">Appointment details</p>
                                                <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
                                                ' . $detailsRows . '
                                                </table>
                                            </td>
                                            </tr>
                                        </table>
                                        </td>
                                    </tr>

                                    ' . $zoomHtml . '

                                    <tr>
                                        <td style="padding:0 34px 32px 34px;">
                                        <p style="margin:0;font-family:Helvetica,Arial,sans-serif;font-size:14px;line-height:22px;color:#64748b;">If you need to rearrange, please contact the pharmacy.</p>
                                        </td>
                                    </tr>
                                    </table>
                                </td>
                                </tr>
                            </table>
                            </body>
                            </html>';

                                        try {
                                            $fromAddress = config('mail.from.address') ?: 'info@pharmacy-express.co.uk';
                                            $fromName = config('mail.from.name') ?: 'Pharmacy Express';

                                            Mail::html($body, function ($m) use ($email, $subject, $fromAddress, $fromName) {
                                                $m->from($fromAddress, $fromName)
                                                    ->to($email)
                                                    ->subject($subject);
                                            });
                                        } catch (Throwable $mailError) {
                                            \Log::warning('pending_order.create_appointment.email_failed', [
                                                'pending_order_id' => $record->id ?? null,
                                                'reference' => $reference,
                                                'appointment_id' => $appointment->id ?? null,
                                                'email' => $email,
                                                'error' => $mailError->getMessage(),
                                            ]);
                                        }
                                    }

                                    Notification::make()
                                        ->success()
                                        ->title($wasRescheduled ? 'Appointment rescheduled' : 'Appointment created')
                                        ->body(
                                            $wasRescheduled
                                                ? 'The existing appointment has been rescheduled for ' . $reference . ($email ? ' and the patient has been emailed.' : '.')
                                                : 'The appointment has been linked to ' . $reference . (($joinUrl || $startUrl) ? ' and a Zoom link has been created.' : '.') . ($email ? ' The patient has been emailed.' : '')
                                        )
                                        ->send();
                                } catch (Throwable $e) {
                                    Notification::make()
                                        ->danger()
                                        ->title('Could not create appointment')
                                        ->body(substr($e->getMessage(), 0, 200))
                                        ->send();
                                }
                            }),

                            
                         Action::make('addSixMonthReview')
                            ->label('Add 6-month review')
                            ->icon('heroicon-o-plus')
                            ->color('success')
                            ->visible(fn ($record): bool => static::isWeightManagementRecord($record))
                            ->modalHeading('Add 6-month review')
                            ->modalDescription('Record a new 6-month weight management review for this patient. This will be stored in the order history.')
                            ->form([
                                Textarea::make('review')
                                    ->label('Review notes')
                                    ->rows(4)
                                    ->maxLength(1000)
                                    ->required(),
                            ])
                            ->modalSubmitActionLabel('Add review')
                            ->action(function (array $data, $record) {
                                if (! $record) {
                                    Notification::make()
                                        ->title('Order not found')
                                        ->danger()
                                        ->send();
                                    return;
                                }
                                $meta = is_array($record->meta) ? $record->meta : (json_decode($record->meta ?? '[]', true) ?: []);
                                $reviews = data_get($meta, 'six_month_reviews', []);
                                if (! is_array($reviews)) $reviews = [];
                                $reviews[] = [
                                    'text' => $data['review'],
                                    'date' => now()->toDateTimeString(),
                                    'by' => optional(auth()->user())->name ?: 'Admin',
                                ];
                                $meta['six_month_reviews'] = $reviews;
                                $record->meta = $meta;
                                $record->save();
                                Notification::make()
                                    ->title('6-month review added')
                                    ->success()
                                    ->send();
                            }),

                        Action::make('emailSixMonthReview')
                            ->label('Email 6 Months Review')
                            ->icon('heroicon-o-envelope')
                            ->color('warning')
                            ->requiresConfirmation()
                            ->modalHeading('Email 6 Months Review')
                            ->modalDescription('Send the patient an email asking them to complete their six-month weight management review?')
                            ->modalSubmitActionLabel('Send email')
                            ->action(function ($record): void {
                                if (! $record) {
                                    Notification::make()
                                        ->title('Order not found')
                                        ->danger()
                                        ->send();
                                    return;
                                }

                                $meta = is_array($record->meta)
                                    ? $record->meta
                                    : (json_decode($record->meta ?? '[]', true) ?: []);

                                $email = trim((string) (
                                    data_get($meta, 'email')
                                    ?: data_get($meta, 'patient.email')
                                    ?: optional($record->user)->email
                                    ?: ''
                                ));

                                if ($email === '') {
                                    Notification::make()
                                        ->title('No patient email address found')
                                        ->danger()
                                        ->send();
                                    return;
                                }

                                $firstName = trim((string) (
                                    data_get($meta, 'firstName')
                                    ?: data_get($meta, 'first_name')
                                    ?: data_get($meta, 'patient.first_name')
                                    ?: optional($record->user)->first_name
                                    ?: ''
                                ));

                                $name = $firstName !== '' ? $firstName : 'there';
                                $reference = trim((string) ($record->reference ?? ''));
                                $subject = 'Your six-month weight management review – Pharmacy Express';

                                $frontendUrl = rtrim((string) (
                                    config('app.frontend_url')
                                    ?: env('FRONTEND_URL')
                                    ?: 'https://www.pharmacy-express.co.uk'
                                ), '/');

                                $bookingUrl = $frontendUrl . '/appointment/book'
                                    . ($reference !== '' ? '?reference=' . urlencode($reference) : '');

                                $body = implode("\n", [
                                    'Dear ' . $name . ',',
                                    '',
                                    'Our records show that you are now due for your six-month weight management review.',
                                    '',
                                    'As part of our ongoing clinical monitoring and prescribing requirements, we need to verify your current weight to ensure your treatment remains safe and appropriate.',
                                    '',
                                    'As part of your review, you will need to book a short Zoom video consultation. Please use the link below to choose an available appointment.',
                                    '',
                                    'Book your six-month review appointment:',
                                    $bookingUrl,
                                    '',
                                    'Your Zoom link will be sent to you once your appointment has been booked.',
                                    '',
                                    'Please contact Pharmacy Express if you have any difficulty booking your appointment.',
                                    '',
                                    $reference !== '' ? 'Order reference: ' . $reference : '',
                                    '',
                                    'Kind regards,',
                                    'Pharmacy Express',
                                ]);

                                try {
                                    $fromAddress = config('mail.from.address') ?: 'info@pharmacy-express.co.uk';
                                    $fromName = config('mail.from.name') ?: 'Pharmacy Express';

                                    Mail::raw($body, function ($message) use ($email, $subject, $fromAddress, $fromName) {
                                        $message->from($fromAddress, $fromName)
                                            ->to($email)
                                            ->subject($subject);
                                    });

                                    Notification::make()
                                        ->title('Six-month review email sent')
                                        ->body('Email sent to ' . $email)
                                        ->success()
                                        ->send();
                                } catch (Throwable $e) {
                                    report($e);

                                    Notification::make()
                                        ->title('Could not send six-month review email')
                                        ->body(Str::limit($e->getMessage(), 180))
                                        ->danger()
                                        ->send();
                                }
                            }),
                        Action::make('addSixMonthReview')
                            ->label('Add 6-month review')
                            ->button()
                            ->color('warning')
                            ->icon('heroicon-o-calendar-days')
                            ->modalHeading('Add 6-month review')
                            ->modalSubmitActionLabel('Save review')
                            ->form([
                                ToggleButtons::make('height_unit')
                                    ->label('Height units')
                                    ->options([
                                        'metric' => 'Metric',
                                        'imperial' => 'Imperial',
                                    ])
                                    ->default('metric')
                                    ->inline()
                                    ->live(),

                                TextInput::make('height_cm')
                                    ->label('Height (cm)')
                                    ->numeric()
                                    ->step('0.1')
                                    ->visible(fn (Get $get) => $get('height_unit') === 'metric'),

                                TextInput::make('height_ft')
                                    ->label('Height (ft)')
                                    ->numeric()
                                    ->step('1')
                                    ->visible(fn (Get $get) => $get('height_unit') === 'imperial'),

                                TextInput::make('height_in')
                                    ->label('Height (in)')
                                    ->numeric()
                                    ->step('0.1')
                                    ->visible(fn (Get $get) => $get('height_unit') === 'imperial'),

                                ToggleButtons::make('weight_unit')
                                    ->label('Weight units')
                                    ->options([
                                        'metric' => 'Metric',
                                        'imperial' => 'Imperial',
                                    ])
                                    ->default('metric')
                                    ->inline()
                                    ->live(),

                                TextInput::make('weight_kg')
                                    ->label('Weight (kg)')
                                    ->numeric()
                                    ->step('0.1')
                                    ->visible(fn (Get $get) => $get('weight_unit') === 'metric'),

                                TextInput::make('weight_st')
                                    ->label('Weight (st)')
                                    ->numeric()
                                    ->step('0.1')
                                    ->visible(fn (Get $get) => $get('weight_unit') === 'imperial'),

                                TextInput::make('weight_lb')
                                    ->label('Weight (lb)')
                                    ->numeric()
                                    ->step('0.1')
                                    ->visible(fn (Get $get) => $get('weight_unit') === 'imperial'),

                                TextInput::make('bmi')
                                    ->label('BMI')
                                    ->disabled()
                                    ->dehydrated()
                                    ->placeholder('BMI will be calculated after saving'),

                                Textarea::make('review_text')
                                    ->label('Review note')
                                    ->rows(5)
                                    ->placeholder('Write the 6-month review note for this patient.'),
                            ])
                            ->action(function ($record, array $data) {
                                if (! $record) {
                                    return;
                                }

                                $text = trim((string) ($data['review_text'] ?? ''));

                                $heightUnit = $data['height_unit'] ?? 'metric';
                                $weightUnit = $data['weight_unit'] ?? 'metric';

                                $heightCm = null;
                                $weightKg = null;

                                if ($heightUnit === 'metric') {
                                    $heightCm = (float) ($data['height_cm'] ?? 0);
                                } else {
                                    $ft = (float) ($data['height_ft'] ?? 0);
                                    $in = (float) ($data['height_in'] ?? 0);
                                    $heightCm = (($ft * 12) + $in) * 2.54;
                                }

                                if ($weightUnit === 'metric') {
                                    $weightKg = (float) ($data['weight_kg'] ?? 0);
                                } else {
                                    $st = (float) ($data['weight_st'] ?? 0);
                                    $lb = (float) ($data['weight_lb'] ?? 0);
                                    $weightKg = (($st * 14) + $lb) * 0.45359237;
                                }

                                $bmi = null;

                                if ($heightCm > 0 && $weightKg > 0) {
                                    $heightM = $heightCm / 100;
                                    $bmi = round($weightKg / ($heightM * $heightM), 1);
                                }

                                if ($text === '' && ! ($heightCm > 0) && ! ($weightKg > 0)) {
                                    Notification::make()
                                        ->danger()
                                        ->title('Add height, weight or a note')
                                        ->send();

                                    return;
                                }

                                $meta = is_array($record->meta)
                                    ? $record->meta
                                    : (json_decode($record->meta ?? '[]', true) ?: []);

                                $reviews = data_get($meta, 'six_month_reviews', []);

                                if (! is_array($reviews)) {
                                    $reviews = [];
                                }

                                $user = auth()->user();

                                $reviews[] = [
                                    'date' => now()->toIso8601String(),

                                    'height_unit' => $heightUnit,
                                    'height_cm' => $heightCm ?: null,
                                    'height_ft' => $data['height_ft'] ?? null,
                                    'height_in' => $data['height_in'] ?? null,

                                    'weight_unit' => $weightUnit,
                                    'weight_kg' => $weightKg ?: null,
                                    'weight_st' => $data['weight_st'] ?? null,
                                    'weight_lb' => $data['weight_lb'] ?? null,

                                    'bmi' => $bmi,

                                    'text' => $text,
                                    'by' => $user?->name ?: trim(($user?->first_name ?? '') . ' ' . ($user?->last_name ?? '')),
                                    'user_id' => auth()->id(),
                                ];

                                data_set($meta, 'six_month_reviews', $reviews);

                                $record->meta = $meta;
                                $record->save();

                                Notification::make()
                                    ->success()
                                    ->title('6-month review saved')
                                    ->send();
                            }),

                            Action::make('deleteSixMonthReview')
                                ->label('Delete 6-month review')
                                ->button()
                                ->color('gray')
                                ->icon('heroicon-o-trash')
                                ->requiresConfirmation()
                                ->modalHeading('Delete 6-month review')
                                ->modalDescription('Select one saved 6-month review entry to delete for this patient.')
                                ->modalSubmitActionLabel('Delete review')
                                ->form([
                                    Select::make('review_entry')
                                        ->label('Select review')
                                        ->options(function ($record): array {
                                            if (! $record) {
                                                return [];
                                            }

                                            $userId = (int) ($record->user_id ?? optional($record->user)->id ?? 0);

                                            if ($userId < 1) {
                                                return [];
                                            }

                                            $formatNumber = function ($value, int $decimals = 1): string {
                                                if ($value === null || $value === '') {
                                                    return '';
                                                }

                                                $formatted = number_format((float) $value, $decimals, '.', '');

                                                return str_contains($formatted, '.')
                                                    ? rtrim(rtrim($formatted, '0'), '.')
                                                    : $formatted;
                                            };

                                            $rows = collect();

                                            $collectFromRecord = function ($sourceRecord, string $sourceType) use (&$rows, $formatNumber) {
                                                if (! $sourceRecord) {
                                                    return;
                                                }

                                                $meta = is_array($sourceRecord->meta)
                                                    ? $sourceRecord->meta
                                                    : (json_decode($sourceRecord->meta ?? '[]', true) ?: []);

                                                $reviews = data_get($meta, 'six_month_reviews', []);

                                                if (! is_array($reviews)) {
                                                    return;
                                                }

                                                foreach ($reviews as $index => $review) {
                                                    if (! is_array($review)) {
                                                        continue;
                                                    }

                                                    $text = trim((string) ($review['text'] ?? $review['review'] ?? $review['note'] ?? ''));

                                                    $date = $review['date'] ?? $review['created_at'] ?? $sourceRecord->created_at ?? null;

                                                    try {
                                                        $dateText = $date ? Carbon::parse($date)->format('d-m-Y H:i') : '—';
                                                    } catch (Throwable $e) {
                                                        $dateText = (string) $date;
                                                    }

                                                    $heightUnit = strtolower(trim((string) ($review['height_unit'] ?? '')));
                                                    $weightUnit = strtolower(trim((string) ($review['weight_unit'] ?? '')));

                                                    $heightText = '';
                                                    if ($heightUnit === 'imperial') {
                                                        $heightParts = [];

                                                        if (($review['height_ft'] ?? null) !== null && $review['height_ft'] !== '') {
                                                            $heightParts[] = $formatNumber($review['height_ft']) . ' ft';
                                                        }

                                                        if (($review['height_in'] ?? null) !== null && $review['height_in'] !== '') {
                                                            $heightParts[] = $formatNumber($review['height_in']) . ' in';
                                                        }

                                                        $heightText = trim(implode(' ', $heightParts));
                                                    } elseif (($review['height_cm'] ?? null) !== null && $review['height_cm'] !== '') {
                                                        $heightText = $formatNumber($review['height_cm']) . ' cm';
                                                    }

                                                    $weightText = '';
                                                    if ($weightUnit === 'imperial') {
                                                        $weightParts = [];

                                                        if (($review['weight_st'] ?? null) !== null && $review['weight_st'] !== '') {
                                                            $weightParts[] = $formatNumber($review['weight_st']) . ' st';
                                                        }

                                                        if (($review['weight_lb'] ?? null) !== null && $review['weight_lb'] !== '') {
                                                            $weightParts[] = $formatNumber($review['weight_lb']) . ' lb';
                                                        }

                                                        $weightText = trim(implode(' ', $weightParts));
                                                    } elseif (($review['weight_kg'] ?? null) !== null && $review['weight_kg'] !== '') {
                                                        $weightText = $formatNumber($review['weight_kg']) . ' kg';
                                                    }

                                                    $bmiText = '';
                                                    if (($review['bmi'] ?? null) !== null && $review['bmi'] !== '') {
                                                        $bmiText = $formatNumber($review['bmi']);
                                                    }

                                                    $measurementParts = [];

                                                    if ($heightText !== '') {
                                                        $measurementParts[] = 'Height: ' . $heightText;
                                                    }

                                                    if ($weightText !== '') {
                                                        $measurementParts[] = 'Weight: ' . $weightText;
                                                    }

                                                    if ($bmiText !== '') {
                                                        $measurementParts[] = 'BMI: ' . $bmiText;
                                                    }

                                                    if ($text === '' && empty($measurementParts)) {
                                                        continue;
                                                    }

                                                    $details = trim(implode(' ', array_filter([
                                                        implode(' | ', $measurementParts),
                                                        $text,
                                                    ], fn ($value) => trim((string) $value) !== '')));

                                                    $id = implode('|', [
                                                        $sourceType,
                                                        $sourceRecord->getKey(),
                                                        $index,
                                                    ]);

                                                    $label = '[' . $dateText . '] ' . ($details !== '' ? $details : '6-month review');

                                                    $rows->put($id, mb_strlen($label) > 140 ? mb_substr($label, 0, 140) . '…' : $label);
                                                }
                                            };

                                            PendingOrder::query()
                                                ->where('user_id', $userId)
                                                ->whereNotNull('meta')
                                                ->latest('id')
                                                ->limit(50)
                                                ->get()
                                                ->each(fn ($pending) => $collectFromRecord($pending, 'pending'));

                                            Order::query()
                                                ->where('user_id', $userId)
                                                ->whereNotNull('meta')
                                                ->latest('id')
                                                ->limit(50)
                                                ->get()
                                                ->each(fn ($order) => $collectFromRecord($order, 'order'));

                                            return $rows->all();
                                        })
                                        ->searchable()
                                        ->required(),
                                ])
                                ->action(function ($record, array $data) {
                                    if (! $record) {
                                        return;
                                    }

                                    $selected = (string) ($data['review_entry'] ?? '');

                                    if ($selected === '') {
                                        return;
                                    }

                                    [$sourceType, $sourceId, $index] = array_pad(explode('|', $selected), 3, null);

                                    $sourceId = (int) $sourceId;
                                    $index = (int) $index;

                                    $sourceRecord = match ($sourceType) {
                                        'pending' => PendingOrder::find($sourceId),
                                        'order' => Order::find($sourceId),
                                        default => null,
                                    };

                                    if (! $sourceRecord) {
                                        Notification::make()
                                            ->danger()
                                            ->title('Review could not be found')
                                            ->send();

                                        return;
                                    }

                                    $meta = is_array($sourceRecord->meta)
                                        ? $sourceRecord->meta
                                        : (json_decode($sourceRecord->meta ?? '[]', true) ?: []);

                                    $reviews = data_get($meta, 'six_month_reviews', []);

                                    if (! is_array($reviews) || ! array_key_exists($index, $reviews)) {
                                        Notification::make()
                                            ->danger()
                                            ->title('Review could not be found')
                                            ->send();

                                        return;
                                    }

                                    unset($reviews[$index]);

                                    $reviews = array_values($reviews);

                                    if (empty($reviews)) {
                                        data_forget($meta, 'six_month_reviews');
                                    } else {
                                        data_set($meta, 'six_month_reviews', $reviews);
                                    }

                                    $sourceRecord->meta = $meta;
                                    $sourceRecord->save();

                                    Notification::make()
                                        ->success()
                                        ->title('6-month review deleted')
                                        ->send();
                                }),
                    
                            ]),
            ])
            ->defaultSort('paid_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPendingOrders::route('/'),
      
        ];
    }

   

    public static function getNavigationBadge(): ?string
    {
        $count = AdminNavigationCounts::all()['pending'];

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return AdminNavigationCounts::all()['pending'] > 0 ? 'warning' : 'gray';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['reference'];
    }
}
