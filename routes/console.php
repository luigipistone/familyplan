<?php

use App\Models\User;
use App\Support\BackupManager;
use App\Support\Milanese\ContentImporter;
use App\Support\ReminderPushSender;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::command('inspire', fn () => $this->comment(Inspiring::quote()));

Artisan::command('familyplan:send-reminders', function (ReminderPushSender $sender) {
    $sent = $sender->sendDueReminders();
    $this->info("Reminder push inviati: {$sent}");
})->purpose('Invia le notifiche push dei promemoria FamilyPlan in scadenza');

Artisan::command('familyplan:run-scheduled-backups', function (BackupManager $backupManager) {
    $created = $backupManager->runScheduledBackup();
    $this->info($created ? 'Backup automatico creato.' : 'Nessun backup dovuto.');
})->purpose('Esegue i backup automatici FamilyPlan quando dovuti');

Artisan::command('familyplan:prune-automatic-backups', function (BackupManager $backupManager) {
    $deleted = $backupManager->pruneAutomaticBackups();
    $this->info("Backup automatici precedenti eliminati: {$deleted}. Conservati gli ultimi 5.");
})->purpose('Conserva gli ultimi cinque backup automatici senza eliminare quelli manuali');

Artisan::command('milanese:import {--check : Controlla soltanto il catalogo}', function (ContentImporter $importer) {
    $catalog = $importer->read();
    $errors = $importer->validate($catalog);
    if ($errors) {
        foreach ($errors as $error) {
            $this->error($error);
        }

        return 1;
    }
    if ($this->option('check')) {
        $this->info('Integrità del catalogo verificata.');

        return 0;
    }
    $counts = $importer->import($catalog);
    $this->info(json_encode($counts, JSON_UNESCAPED_UNICODE));
    if (! $importer->readiness()['ready']) {
        $this->warn('Il corso completo non è ancora pronto: vedere docs/MILANESE.md.');
    }

    return 0;
})->purpose('Importa i contenuti milanesi versionati senza eliminare progressi');

Artisan::command('milanese:grant-owner', function () {
    $name = config('milanese.owner_name');
    $matches = User::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->get();
    if ($matches->count() !== 1 || ! $matches->first()->is_active) {
        $this->error('Serve un solo profilo attivo con il nome configurato. Nessuna modifica applicata.');

        return 1;
    }
    DB::transaction(function () use ($matches) {
        User::where('can_learn_milanese', true)->update(['can_learn_milanese' => false]);
        $matches->first()->forceFill(['can_learn_milanese' => true])->save();
    });
    $this->info('Permesso dedicato abilitato soltanto al profilo configurato.');

    return 0;
})->purpose('Abilita esplicitamente il solo profilo personale, senza assegnazioni automatiche');

Artisan::command('milanese:verify-course', function (ContentImporter $importer) {
    $report = $importer->readiness();
    $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    if (! $report['ready']) {
        $this->error('Corso completo NON pronto. Non pubblicare come percorso completo.');

        return 1;
    }
    $this->info('Obiettivi quantitativi e integrità del corso verificati.');

    return 0;
})->purpose('Blocca la certificazione di completezza finché mancano contenuti verificati');
