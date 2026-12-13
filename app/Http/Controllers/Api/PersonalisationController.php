<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PersonalisationController extends Controller
{
    private const AI_MODULES = ['planning','finance','goals','health','wellbeing','spiritual','notes','meetings','network','education','relationships'];
    private const FOCUSES = ['money','day','goals','health','work','growth','everything'];

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        return response()->json([
            'ai_data_permissions' => $user->aiDataPermissions(),
            'onboarding_focuses' => $user->onboarding_focuses ?? [],
            'onboarding_completed' => ! is_null($user->onboarding_completed_at),
            'engagement_notification_preferences' => $user->engagementNotificationPreferences(),
            // Lets the app show the admin-only "Client payment alerts" switch.
            'client_payment_alerts_available' => $user->canReceiveClientPaymentAlerts(),
            // SMS reminders are Premium; the app shows the switch with this phone.
            'sms_reminders_available' => $user->hasActiveAccess(),
            'sms_phone' => $user->smsPhone(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ai_data_permissions' => ['sometimes','array'],
            'ai_data_permissions.*' => [Rule::in(self::AI_MODULES)],
            'onboarding_focuses' => ['sometimes','array','max:7'],
            'onboarding_focuses.*' => [Rule::in(self::FOCUSES)],
            'complete_onboarding' => ['sometimes','boolean'],
            'engagement_notification_preferences' => ['sometimes','array'],
            'engagement_notification_preferences.*' => ['boolean'],
            'sms_phone' => ['sometimes', 'nullable', 'string', 'regex:/^\+?[0-9 ]{7,20}$/'],
        ]);

        $user = $request->user();
        if (array_key_exists('ai_data_permissions', $data)) $user->ai_data_permissions = array_values(array_unique($data['ai_data_permissions']));
        if (array_key_exists('onboarding_focuses', $data)) $user->onboarding_focuses = array_values(array_unique($data['onboarding_focuses']));
        if (!empty($data['complete_onboarding'])) $user->onboarding_completed_at = now();
        if (array_key_exists('engagement_notification_preferences', $data)) {
            $allowed = ['goal_progress','monthly_review','finance_insights','productivity_nudges','spiritual_insights','subscription_reminders','daily_affirmations','weekly_appreciation','product_updates','sms_reminders'];
            if ($user->canReceiveClientPaymentAlerts()) {
                $allowed[] = 'client_payment_alerts';
            }
            // Merge rather than replace, so a client that only knows some
            // of the keys (e.g. an older app build) doesn't reset the rest.
            $saved = is_array($user->engagement_notification_preferences) ? $user->engagement_notification_preferences : [];
            $user->engagement_notification_preferences = array_replace(
                $saved,
                collect($data['engagement_notification_preferences'])->only($allowed)->map(fn ($v) => (bool) $v)->all()
            );
        }
        if (array_key_exists('sms_phone', $data)) {
            $user->forceFill(['phone_number' => $data['sms_phone'] ? trim($data['sms_phone']) : null]);
        }
        $user->save();

        return $this->show($request);
    }
}
