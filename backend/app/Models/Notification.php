<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    /** Apply notification visibility without rewriting historical records. */
    public function scopeVisibleTo($query, User $user)
    {
        $query->where('user_id', $user->id);
        if ($user->role === 'vet') {
            $query->where(fn ($q) => $q->whereNull('type')->orWhere('type', '!=', 'Sensor Alert'));
        }
        if ($user->role === 'super_admin') {
            $query->where(fn ($q) => $q->whereNull('type')->orWhereNotIn('type', [
                'Request Update', 'Inspection Scheduled', 'Inspection Rescheduled', 'Inspection Cancelled', 'Inspection Completed',
            ]));
        }
        if ($user->role === 'admin') {
            $query->where(fn ($q) => $q->whereNull('type')->orWhere('type', '!=', 'Request Update'));
            // This exact historical template confirms the scheduler's own
            // action. Other assignment notices must remain visible.
            $query->whereNot(fn ($self) => $self
                ->whereNotNull('type')->where('type', 'Inspection Scheduled')
                ->whereNotNull('title')->where('title', 'Inspection Scheduled')
                ->whereNotNull('link')->where('link', '/admin/inspections')
                ->whereNotNull('message')->where('message', 'like', 'You scheduled an inspection for "%'));
        }
        $query->whereNot(function ($retired) {
                $retired->where(function ($service) {
                    $service->where(fn ($q) => $q->whereNotNull('type')->where('type', 'Request Update'))
                        ->orWhere(fn ($q) => $q->whereNotNull('link')->whereIn('link', [
                            '/farmowner/service-requests', '/admin/service-requests',
                            '/superadmin/service-requests', '/vet/vaccination-requests',
                        ]));
                })->where(function ($content) {
                    // Match the request subject, not an Odor/Fly phrase in a
                    // legitimate Vet request's reason or a Control Document.
                    foreach (\App\Support\ServiceTypes::RETIRED as $type) {
                        foreach (['Your ', 'The ', 'New ', ''] as $prefix) {
                            $content->orWhere(fn ($q) => $q->whereNotNull('message')
                                ->where(fn ($q) => $q->where('message', $prefix.$type)
                                    ->orWhere('message', 'like', $prefix.$type.' %')));
                        }
                        $content->orWhere(fn ($q) => $q->whereNotNull('title')
                            ->where(fn ($q) => $q->where('title', $type)
                                ->orWhere('title', 'like', $type.' %')));
                    }
                });
            });
        return $query;
    }

    protected $fillable = ['user_id', 'title', 'message', 'type', 'link', 'is_read'];

    protected $casts = [
        'is_read' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
