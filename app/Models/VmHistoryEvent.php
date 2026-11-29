<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VmHistoryEvent extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public const LABELS = [
        'created' => 'ایجاد ماشین',
        'provisioning' => 'آماده‌سازی',
        'renamed' => 'تغییر نام',
        'transferred' => 'انتقال مالکیت',
        'moved' => 'تغییر محل استقرار',
        'changed' => 'تغییر پیکربندی',
        'delete_requested' => 'درخواست حذف',
        'deleted' => 'حذف ماشین',
        'purged' => 'حذف رکورد ماشین',
        'power' => 'عملیات روشن یا خاموش کردن',
        'upgrade' => 'ارتقای منابع',
        'rebuild' => 'بازسازی',
    ];

    protected function casts(): array
    {
        return ['changes' => 'array', 'occurred_at' => 'datetime'];
    }
}
