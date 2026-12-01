<?php

namespace App\Http\Middleware;

use App\Services\LearningTeacherSyncService;
use App\Services\ModuleService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureLearningTeacherAssigned
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $isScopedTeacher = $user?->isTeacher()
            && ! $user->isSuperAdmin()
            && ! $user->isPrincipal()
            && ! $user->hasRole('administrator');

        if ($isScopedTeacher) {
            // A theory routine assignment already says which faculty/subject
            // this teacher teaches — derive Learning access from it instead
            // of requiring an admin to set it up separately in Teacher Maps.
            app(LearningTeacherSyncService::class)->syncFromRoutine($user);
        }

        if (! $isScopedTeacher || $user->assignedLearningClasses()->exists()) {
            return $next($request);
        }

        $message = 'Learning access will appear after a class is allocated to your teacher account.';

        if ($request->expectsJson()) {
            abort(403, $message);
        }

        if (ModuleService::enabled('hajiri')) {
            return redirect()->route('hajiri.home')->with('message', $message);
        }

        abort(403, $message);
    }
}
