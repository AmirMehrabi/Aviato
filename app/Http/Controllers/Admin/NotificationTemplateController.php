<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\DeliverCorporateNotification;
use App\Mail\BrandedNotificationMail;
use App\Models\AppSetting;
use App\Services\Notifications\NotificationTemplates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

class NotificationTemplateController extends Controller
{
    public function index(NotificationTemplates $templates)
    {
        return view('admin.settings.notification-templates', [
            'templates' => $templates->all(), 'defaults' => $templates->catalog(), 'branding' => $templates->branding(),
            'deliveries' => DB::table('notification_deliveries')->latest('id')->paginate(20),
            'smsNotifications' => $this->smsNotifications($templates),
        ]);
    }

    private function smsNotifications(NotificationTemplates $templates): array
    {
        $ticketEvents = [
            ['name' => 'تیکت جدید برای مشتری', 'key' => AppSetting::TICKET_KAVENEGAR_CUSTOMER_CREATED_TEMPLATE],
            ['name' => 'تیکت جدید برای مدیر', 'key' => AppSetting::TICKET_KAVENEGAR_ADMIN_NEW_TEMPLATE],
            ['name' => 'پاسخ مشتری برای مدیر', 'key' => AppSetting::TICKET_KAVENEGAR_ADMIN_REPLY_TEMPLATE],
            ['name' => 'پاسخ مدیر برای مشتری', 'key' => AppSetting::TICKET_KAVENEGAR_CUSTOMER_REPLY_TEMPLATE],
            ['name' => 'واگذاری تیکت', 'key' => AppSetting::TICKET_KAVENEGAR_ASSIGNMENT_TEMPLATE],
        ];
        $rows = [[
            'name' => 'کد ورود / تأیید شماره', 'template' => AppSetting::getValue(AppSetting::KAVENEGAR_TEMPLATE, ''),
            'active' => true, 'note' => 'ضروری؛ در صورت انتخاب Kavenegar و تنظیم نام قالب.',
        ]];
        foreach ($ticketEvents as $event) {
            $rows[] = ['name' => $event['name'], 'template' => AppSetting::getValue($event['key'], ''),
                'active' => AppSetting::ticketSmsNotificationsEnabled(), 'note' => 'کنترل گروهی پیامک تیکت'];
        }
        foreach (DeliverCorporateNotification::smsTemplates() as $event => $definition) {
            $key = 'corporate.template.'.$event;
            $rows[] = ['name' => $event, 'template' => AppSetting::getValue($key, $definition['name']),
                'active' => (bool) AppSetting::getValue('corporate.sms_enabled', true)
                    && ($event !== 'corporate_submitted' || (bool) AppSetting::getValue('corporate.submission_sms_enabled', true)),
                'note' => 'کنترل تنظیمات پیامک حقوقی'];
        }
        $rows[] = ['name' => 'هشدار موجودی منفی فضای کاری', 'template' => AppSetting::customerWalletNegativeSmsTemplate(),
            'active' => AppSetting::customerWalletNegativeSmsEnabled(), 'note' => 'وابسته به تنظیم پیامک مشتری فضای کاری.'];
        foreach (['days' => 'هشدار اعتبار با روزهای باقی‌مانده', 'frozen' => 'قطع شبکه به دلیل اعتبار', 'stopped' => 'خاموشی به دلیل اعتبار', 'restored' => 'برقراری دوباره سرویس'] as $event => $label) {
            $template = (string) AppSetting::getValue('customer.wallet.'.$event.'_sms_template', '');
            $rows[] = ['name' => $label, 'template' => $template,
                'active' => $template !== '' && AppSetting::customerWalletNegativeSmsEnabled(),
                'note' => 'پس از تأیید کاوه‌نگار، در تنظیمات محافظت فضای کاری فعال کنید.'];
        }
        foreach ($templates->all() as $template) {
            if (isset($template['sms_template'])) {
                $rows[] = ['name' => $template['label'], 'template' => $template['sms_template'],
                    'active' => (bool) $template['sms_enabled'], 'note' => $template['sms_tokens']];
            }
        }

        return $rows;
    }

    public function update(Request $request, NotificationTemplates $templates)
    {
        $data = $request->validate([
            'event' => ['required', Rule::in(array_keys($templates->catalog()))],
            'subject' => ['required', 'string', 'max:200', 'not_regex:/[\r\n]/'],
            'body' => ['required', 'string', 'max:10000'],
            'email_enabled' => ['required', 'boolean'], 'in_app_enabled' => ['required', 'boolean'],
            'sms_enabled' => ['sometimes', 'boolean'],
            'sms_template' => ['nullable', 'string', 'max:100', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'restore' => ['nullable', 'boolean'],
        ]);
        foreach (['subject', 'body'] as $field) {
            preg_match_all('/\{\{(.*?)\}\}/', $data[$field], $matches);
            if (array_diff($matches[1], ['machine_id', 'creator_name', 'actor_name', 'deletion_result', 'name', 'title', 'body', 'ticket_number', 'server_name', 'server_ip', 'username', 'amount', 'receipt', 'time', 'ip'])) {
                return back()->withErrors([$field => 'متغیر ناشناخته است. از متغیرهای معرفی‌شده استفاده کنید.'])->withInput();
            }
        }
        $saved = AppSetting::getValue('notifications.templates', []);
        $event = $data['event'];
        $defaults = $templates->catalog()[$event];
        if ($request->boolean('restore')) {
            unset($saved[$event]);
        } else {
            $saved[$event] = [
                'subject' => $data['subject'], 'body' => $data['body'],
                'email_enabled' => $defaults['supports_email'] && ($defaults['required'] || $request->boolean('email_enabled')),
                'in_app_enabled' => $defaults['supports_in_app'] && $request->boolean('in_app_enabled'),
            ];
        }
        if (! $request->boolean('restore') && isset($defaults['sms_template'])) {
            $saved[$event]['sms_enabled'] = $request->boolean('sms_enabled');
            $templateKey = $event === 'vm_created_admin' ? 'sms_template_v2' : 'sms_template';
            $saved[$event][$templateKey] = $data['sms_template'] ?? $defaults['sms_template'];
        }
        AppSetting::setValue('notifications.templates', $saved, 'json', 'notifications');

        return back()->with('status', 'قالب و تنظیمات اعلان ذخیره شد.');
    }

    public function branding(Request $request)
    {
        $data = $request->validate([
            'website' => ['required', 'url:http,https', 'max:500'],
            'logo' => ['required', 'url:http,https', 'max:1000'],
            'tagline' => ['required', 'string', 'max:200'],
        ]);
        foreach ($data as $key => $value) {
            AppSetting::setValue('notifications.'.$key, $value, 'string', 'notifications');
        }

        return back()->with('status', 'هویت ایمیل ذخیره شد.');
    }

    public function preview(Request $request, string $event, NotificationTemplates $templates)
    {
        abort_unless(isset($templates->catalog()[$event]), 404);
        $mail = new BrandedNotificationMail($event, $this->samples(), route('dashboard'), $templates->catalog()[$event]['required'] ? '123456' : null);

        return response($mail->render())->header('Content-Security-Policy', "default-src 'none'; img-src https: http:; font-src https: http:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");
    }

    public function test(Request $request, string $event, NotificationTemplates $templates)
    {
        abort_unless(isset($templates->catalog()[$event]), 404);
        abort_unless($templates->catalog()[$event]['supports_email'], 404);
        $data = $request->validate(['test_email' => ['required', 'email', 'max:255']]);
        try {
            Mail::mailer('settings_smtp')->to($data['test_email'])->send(new BrandedNotificationMail($event, $this->samples(), route('dashboard'), $templates->catalog()[$event]['required'] ? '123456' : null));
        } catch (\Throwable) {
            return back()->withErrors(['test_email' => 'ارسال ناموفق بود. تنظیمات SMTP را بررسی کنید.']);
        }

        return back()->with('status', 'نمونه قالب به سرور ایمیل تحویل داده شد. کد نمونه برای ورود یا بازیابی معتبر نیست.');
    }

    private function samples(): array
    {
        return ['machine_id' => '123', 'creator_name' => 'مشتری نمونه', 'actor_name' => 'کاربر نمونه', 'deletion_result' => 'ماشین از زیرساخت حذف شد.', 'name' => 'همراه آویاتو', 'title' => 'یک خبر از آویاتو', 'body' => 'این یک پیام نمونه برای بررسی قالب است.', 'ticket_number' => 'T-1001', 'server_name' => 'my-cloud', 'server_ip' => '192.0.2.10', 'username' => 'ubuntu', 'initial_password' => 'Example-Only-Change-Me!', 'amount' => '۱۰۰٬۰۰۰ ریال', 'receipt' => 'RCP-00000001', 'time' => now('Asia/Tehran')->format('Y-m-d H:i'), 'ip' => '192.0.2.1'];
    }
}
