<?php

namespace App\Console\Commands;

use App\Mail\ProjectUpdateMail;
use App\Models\Project;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

#[Signature('app:send-action-reminders')]
#[Description('Invia reminder email automatici su azioni in scadenza/scadute')]
class SendActionReminders extends Command
{
    public function handle(): int
    {
        $teamEmails = collect(explode(',', (string) config('services.notifications.team_reminder_emails', '')))
            ->map(fn (string $email): string => trim($email))
            ->filter(fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();

        $projects = Project::query()
            ->with([
                'client:id,company_name,notification_email,contact_email',
                'actionPlans:id,project_id,title,status,responsible,due_date,priority',
            ])
            ->get();

        $sent = 0;
        foreach ($projects as $project) {
            $recipient = $project->client?->notification_email ?: $project->client?->contact_email;
            if (! $recipient) {
                continue;
            }

            $alerts = $project->actionPlans
                ->filter(function ($action): bool {
                    if (! in_array($action->status, ['planned', 'in_progress'], true)) {
                        return false;
                    }
                    if (! $action->due_date) {
                        return false;
                    }

                    $days = now()->diffInDays($action->due_date, false);

                    return $days <= 3;
                })
                ->map(fn ($action): string => sprintf(
                    '%s - scadenza %s - priorita %s - responsabile %s',
                    $action->title,
                    optional($action->due_date)->format('Y-m-d'),
                    $action->priority,
                    $action->responsible ?: '-'
                ))
                ->values()
                ->all();

            if ($alerts === []) {
                continue;
            }

            $payload = [
                'subject' => sprintf('Reminder azioni progetto %s', $project->name),
                'intro' => 'Reminder automatico sulle azioni prossime alla scadenza o scadute.',
                'project_name' => $project->name,
                'client_name' => $project->client?->company_name ?? '-',
                'current_phase' => $project->current_phase,
                'status' => $project->status,
                'kpi' => [
                    'total_hours' => 0,
                    'actions_completed' => 0,
                    'actions_total' => $project->actionPlans->count(),
                    'progress_percentage' => 0,
                ],
                'details' => $alerts,
                'custom_message' => '',
                'attachments' => [],
            ];

            $mailer = Mail::to($recipient);
            if ($teamEmails !== []) {
                $mailer->cc($teamEmails);
            }
            $mailer->send(new ProjectUpdateMail($payload));
            $sent++;
        }

        $this->info("Reminder inviati: {$sent}");

        return self::SUCCESS;
    }
}
