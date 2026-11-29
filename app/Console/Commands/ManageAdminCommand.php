<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ManageAdminCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'zenbase:admin
        {--action= : Action à exécuter (reset-password, set-credentials, create)}
        {--email= : Adresse e-mail du compte administrateur existant (ou nouvel e-mail pour create)}
        {--new-email= : Nouvelle adresse e-mail administrateur à définir}
        {--password= : Nouveau mot de passe (min. 8 caractères)}
        {--name= : Nom complet du compte administrateur (optionnel)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Gérer les comptes administrateurs Zenbase (réinitialiser un mot de passe, définir un nouvel e-mail et mot de passe ou créer un administrateur).';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! (bool) config('zenbase.admin_cli_enabled', false)) {
            $this->error('Exécution refusée : la commande « zenbase:admin » est désactivée par sécurité.');
            $this->line('Pour l\'autoriser temporairement, définissez <comment>ZENBASE_ADMIN_CLI_ENABLED=true</comment> dans votre fichier <comment>.env</comment> (puis exécutez <comment>php artisan config:clear</comment> si la configuration est en cache).');

            return self::FAILURE;
        }

        $action = $this->resolveAction();

        if ($action === null) {
            return self::FAILURE;
        }

        return match ($action) {
            'reset-password' => $this->handleResetPassword(),
            'set-credentials' => $this->handleSetCredentials(),
            'create' => $this->handleCreateAdmin(),
            default => $this->failWithMessage("Action non reconnue : [{$action}]. Actions autorisées : reset-password, set-credentials, create."),
        };
    }

    /**
     * Resolve the action either from --action option or interactive prompt.
     */
    private function resolveAction(): ?string
    {
        $rawAction = $this->option('action');

        if (is_string($rawAction) && trim($rawAction) !== '') {
            $normalized = strtolower(trim($rawAction));

            if ($normalized === 'update-credentials') {
                return 'set-credentials';
            }

            if (! in_array($normalized, ['reset-password', 'set-credentials', 'create'], true)) {
                $this->error("Action non reconnue : [{$rawAction}]. Actions autorisées : reset-password, set-credentials, create.");

                return null;
            }

            return $normalized;
        }

        // Infer action from provided flags when running non-interactively
        if (is_string($this->option('new-email')) && trim($this->option('new-email')) !== '') {
            return 'set-credentials';
        }

        $choice = $this->choice(
            'Quelle opération administrateur souhaitez-vous effectuer ?',
            [
                'reset-password' => "Réinitialiser le mot de passe d'un administrateur existant",
                'set-credentials' => 'Définir un nouvel e-mail et un nouveau mot de passe administrateur',
                'create' => 'Créer un nouveau compte administrateur',
            ],
            'reset-password',
        );

        return is_string($choice) ? $choice : null;
    }

    /**
     * Reset the password of an existing administrator account.
     */
    private function handleResetPassword(): int
    {
        $admin = $this->selectExistingAdmin();

        if (! $admin instanceof User) {
            return self::FAILURE;
        }

        $password = $this->resolvePassword();
        if ($password === null) {
            return self::FAILURE;
        }

        $admin->forceFill([
            'password' => $password,
            'is_suspended' => false,
        ])->save();

        $this->info("Le mot de passe du compte administrateur « {$admin->email} » a été réinitialisé avec succès.");

        return self::SUCCESS;
    }

    /**
     * Update an existing administrator's email and password, or create the initial admin if none exists.
     */
    private function handleSetCredentials(): int
    {
        $admins = User::query()
            ->where('is_admin', true)
            ->orderBy('id')
            ->get();

        $targetAdmin = null;

        if ($admins->isNotEmpty()) {
            $targetAdmin = $this->selectExistingAdmin();
            if (! $targetAdmin instanceof User) {
                return self::FAILURE;
            }
        } else {
            $this->warn("Aucun compte administrateur existant n'a été trouvé. Un nouveau compte administrateur va être créé.");
        }

        $newEmailOption = $this->option('new-email');
        $rawNewEmail = is_string($newEmailOption) && trim($newEmailOption) !== ''
            ? $newEmailOption
            : (! $targetAdmin instanceof User && is_string($this->option('email')) && trim($this->option('email')) !== ''
                ? $this->option('email')
                : $this->ask('Nouvel e-mail administrateur'));

        if (! is_string($rawNewEmail) || trim($rawNewEmail) === '') {
            return $this->failWithMessage('Une adresse e-mail valide est requise.');
        }

        $newEmail = mb_strtolower(trim($rawNewEmail));

        $emailRules = [
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                $targetAdmin instanceof User
                    ? Rule::unique('users', 'email')->ignore($targetAdmin->id)
                    : Rule::unique('users', 'email'),
            ],
        ];

        $validator = Validator::make(['email' => $newEmail], $emailRules);
        if ($validator->fails()) {
            return $this->failWithMessage((string) $validator->errors()->first('email'));
        }

        $password = $this->resolvePassword();
        if ($password === null) {
            return self::FAILURE;
        }

        $nameOption = $this->option('name');
        $customName = is_string($nameOption) && trim($nameOption) !== '' ? trim($nameOption) : null;

        if ($targetAdmin instanceof User) {
            $previousEmail = $targetAdmin->email;
            $updates = [
                'email' => $newEmail,
                'password' => $password,
                'is_admin' => true,
                'is_suspended' => false,
                'email_verified_at' => $targetAdmin->email_verified_at ?? now(),
            ];

            if ($customName !== null) {
                $updates['name'] = $customName;
            }

            $targetAdmin->forceFill($updates)->save();

            $this->info("Identifiants administrateur mis à jour ({$previousEmail} → {$targetAdmin->email}).");

            return self::SUCCESS;
        }

        $name = $customName ?? (string) $this->ask('Nom complet de l\'administrateur', 'Super Admin Zenbase');
        $cleanName = trim($name) !== '' ? trim($name) : 'Super Admin Zenbase';

        $created = new User;
        $created->forceFill([
            'name' => $cleanName,
            'email' => $newEmail,
            'password' => $password,
            'is_admin' => true,
            'is_suspended' => false,
            'email_verified_at' => now(),
        ])->save();

        $this->info("Compte administrateur « {$created->email} » créé avec succès.");

        return self::SUCCESS;
    }

    /**
     * Create a brand new administrator account.
     */
    private function handleCreateAdmin(): int
    {
        $rawEmail = $this->option('email') ?: $this->option('new-email');
        if (! is_string($rawEmail) || trim($rawEmail) === '') {
            $rawEmail = $this->ask('Adresse e-mail du nouvel administrateur');
        }

        if (! is_string($rawEmail) || trim($rawEmail) === '') {
            return $this->failWithMessage('Une adresse e-mail valide est requise.');
        }

        $email = mb_strtolower(trim($rawEmail));

        $validator = Validator::make(['email' => $email], [
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
        ]);

        if ($validator->fails()) {
            return $this->failWithMessage((string) $validator->errors()->first('email'));
        }

        $nameOption = $this->option('name');
        $name = is_string($nameOption) && trim($nameOption) !== ''
            ? trim($nameOption)
            : (string) $this->ask('Nom complet de l\'administrateur', 'Super Admin Zenbase');
        $cleanName = trim($name) !== '' ? trim($name) : 'Super Admin Zenbase';

        $password = $this->resolvePassword();
        if ($password === null) {
            return self::FAILURE;
        }

        $admin = new User;
        $admin->forceFill([
            'name' => $cleanName,
            'email' => $email,
            'password' => $password,
            'is_admin' => true,
            'is_suspended' => false,
            'email_verified_at' => now(),
        ])->save();

        $this->info("Nouveau compte administrateur « {$admin->email} » ({$admin->name}) créé avec succès.");

        return self::SUCCESS;
    }

    /**
     * Locate an existing administrator user via --email option or interactive selection.
     */
    private function selectExistingAdmin(): ?User
    {
        $emailOption = $this->option('email');

        if (is_string($emailOption) && trim($emailOption) !== '') {
            $email = mb_strtolower(trim($emailOption));
            $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

            if (! $user instanceof User) {
                $this->error("Aucun compte trouvé avec l'adresse e-mail « {$email} ».");

                return null;
            }

            if (! $user->is_admin) {
                $this->error("Le compte « {$email} » n'est pas un compte administrateur.");

                return null;
            }

            return $user;
        }

        $admins = User::query()
            ->where('is_admin', true)
            ->orderBy('id')
            ->get();

        if ($admins->isEmpty()) {
            $this->error('Aucun compte administrateur existant trouvé.');

            return null;
        }

        if ($admins->count() === 1) {
            /** @var User $onlyAdmin */
            $onlyAdmin = $admins->first();
            $this->line("Administrateur ciblé : <comment>{$onlyAdmin->name}</comment> ({$onlyAdmin->email})");

            return $onlyAdmin;
        }

        /** @var array<int, string> $emails */
        $emails = $admins->pluck('email')->all();
        $selectedEmail = $this->choice('Sélectionnez le compte administrateur à modifier', $emails);

        if (! is_string($selectedEmail)) {
            return null;
        }

        return $admins->firstWhere('email', $selectedEmail);
    }

    /**
     * Obtain and validate the new password from --password option or interactive secret prompts.
     */
    private function resolvePassword(): ?string
    {
        $passwordOption = $this->option('password');

        if (is_string($passwordOption) && $passwordOption !== '') {
            $password = $passwordOption;
        } else {
            $secret = $this->secret('Nouveau mot de passe (min. 8 caractères)');
            if (! is_string($secret) || $secret === '') {
                $this->error('Le mot de passe est requis.');

                return null;
            }

            $confirmation = $this->secret('Confirmez le nouveau mot de passe');
            if ($secret !== $confirmation) {
                $this->error('La confirmation du mot de passe ne correspond pas.');

                return null;
            }

            $password = $secret;
        }

        $validator = Validator::make(['password' => $password], [
            'password' => ['required', 'string', 'min:8', 'max:255'],
        ]);

        if ($validator->fails()) {
            $this->error((string) $validator->errors()->first('password'));

            return null;
        }

        return $password;
    }

    /**
     * Output an error message and return failure status code.
     */
    private function failWithMessage(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
