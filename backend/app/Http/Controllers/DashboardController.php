<?php

namespace App\Http\Controllers;

use App\Http\Resources\DashboardActivityResource;
use App\Models\TaskHistory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DashboardController extends Controller
{
    /**
     * عرض آخر 10 نشاطات فعلية (Recent Activities) للـ Admin فقط.
     *
     * يعرض سجل الأنشطة المرتب من الأحدث إلى الأقدم مع اسم المستخدم والمهمة المرتبطة.
     */
    public function recentActivities(Request $request): AnonymousResourceCollection
    {
        $activities = TaskHistory::query()
            ->with(['user:id,name', 'task:id,title'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        return DashboardActivityResource::collection($activities);
    }
}
