<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Story;
use App\Enums\UserRole;
use Illuminate\Auth\Access\HandlesAuthorization;

class StoryPolicy
{
    use HandlesAuthorization;


    /**
     * Determine whether the user can view any models.
     *
     * @param  \App\Models\User  $user
     * @return \Illuminate\Auth\Access\Response|bool
     */
    public function viewAny(User $user)
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     *
     * @param  \App\Models\User  $user
     * @param  \App\Models\Story  $story
     * @return \Illuminate\Auth\Access\Response|bool
     */
    public function view(User $user, Story $story)
    {
        return $this->customerCanReach($user, $story);
    }

    /**
     * Determine whether the user can create models.
     *
     * @param  \App\Models\User  $user
     * @return \Illuminate\Auth\Access\Response|bool
     */
    public function create(User $user)
    {
        return true;
    }

    /**
     * Determine whether the user can update the model.
     *
     * @param  \App\Models\User  $user
     * @param  \App\Models\Story  $story
     * @return \Illuminate\Auth\Access\Response|bool
     */
    public function update(User $user, Story $story)
    {
        return $this->customerCanReach($user, $story);
    }

    /**
     * Determine whether the user can delete the model.
     *
     * @param  \App\Models\User  $user
     * @param  \App\Models\Story  $story
     * @return \Illuminate\Auth\Access\Response|bool
     */
    public function delete(User $user, Story $story)
    {
        return $user->hasRole(UserRole::Admin) || $user->hasRole(UserRole::Developer);
    }

    /**
     * Determine whether the user can restore the model.
     *
     * @param  \App\Models\User  $user
     * @param  \App\Models\Story  $story
     * @return \Illuminate\Auth\Access\Response|bool
     */
    public function restore(User $user, Story $story)
    {
        return $user->hasRole(UserRole::Admin) || $user->hasRole(UserRole::Developer);
    }

    /**
     * Determine whether the user can permanently delete the model.
     *
     * @param  \App\Models\User  $user
     * @param  \App\Models\Story  $story
     * @return \Illuminate\Auth\Access\Response|bool
     */
    public function forceDelete(User $user, Story $story)
    {
        return $user->hasRole(UserRole::Admin) || $user->hasRole(UserRole::Developer);
    }

    /**
     * Isolamento fra clienti (oc:9187, R11).
     *
     * Un utente cliente raggiunge solo le Story create da un utente del suo stesso cliente,
     * anche aprendole per indirizzo diretto: il filtro delle liste nasconde, il permesso nega.
     * Per ogni altro ruolo il comportamento resta invariato.
     */
    private function customerCanReach(User $user, Story $story): bool
    {
        if (! $user->hasRole(UserRole::Customer)) {
            return true;
        }

        // Rete di sicurezza per i dati esistenti (oc:9187): al 17/12/2026 ci sono 58 utenti
        // con ruolo cliente, di cui 27 non collegati ad alcun cliente — il backfill della
        // migration associa i soli referenti principali. Senza questa riga quei 27
        // perderebbero l'accesso ai propri stessi ticket al primo deploy.
        // La regola voluta è «un utente cliente ha sempre un cliente»: quando i 27 saranno
        // collegati e una validazione la imporrà, questo ramo diventa codice morto e si toglie.
        if ($story->creator_id === $user->id) {
            return true;
        }

        $customer = $user->customer;

        return $customer !== null && in_array($story->creator_id, $customer->memberIds(), true);
    }
}
