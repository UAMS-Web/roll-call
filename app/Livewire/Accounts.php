<?php

namespace App\Livewire;

use App\Livewire\Concerns\ReadsNullTextAsEmpty;
use App\Support\AccountLists;
use App\Support\Scope;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Section 7: account lists for the user audits Web Services already does, each exportable as CSV.
 */
#[Layout('components.layouts.app')]
#[Title('Accounts')]
class Accounts extends Component
{
    use ReadsNullTextAsEmpty;

    #[Url]
    public string $list = 'admins';

    public function show(string $list): void
    {
        $this->list = array_key_exists($list, AccountLists::LISTS) ? $list : 'admins';
    }

    public function render(): View
    {
        if (! array_key_exists($this->list, AccountLists::LISTS)) {
            $this->list = 'admins';
        }

        return view('livewire.accounts', [
            'accounts' => AccountLists::get($this->list, Scope::current()),
            'lists' => AccountLists::LISTS,
        ]);
    }
}
