<?php

namespace App\Filament\Auth;

use Illuminate\Http\RedirectResponse;
use Livewire\Component;

/**
 * Every panel login URL (operations/sales/business-development/
 * quality-export/admin) sends people to the single Desh Maya
 * login at /sync, which redirects each user to their own dashboard.
 */
class SyncRedirectLogin extends Component
{
    public function mount(): RedirectResponse
    {
        return redirect('/sync');
    }

    public function render(): string
    {
        return '<div></div>';
    }
}
