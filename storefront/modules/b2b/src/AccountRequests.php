<?php

namespace Laragento\B2B;

use App\Jobs\SendLetter;
use App\Letters;
use App\PasswordLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laragento\Events\CustomerRegistering;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Customers;
use Laragento\Modules\Emails;
use Laragento\Modules\ModuleException;

/**
 * Accounts only through an admin. A visitor sends a request, in the table laragento_account_request. There is no customer in Magento until an
 * admin approves it; then the customer gets a letter with a link to set the password, so the email is surely theirs. An admin can also make a
 * customer without a request.
 */
class AccountRequests
{
    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected bool $isAdmin = false;

    public function __construct(protected Customers $customers, protected Companies $companies, protected Letters $letters, protected PasswordLink $links, protected Emails $emails) {}

    public function find(int $id): ?object
    {
        return DB::table('laragento_account_request')->find($id);
    }

    /** @param array{email: string, firstname: string, lastname: string, company?: ?string, telephone?: ?string, message?: ?string} $fields */
    public function ask(array $fields, int $store): void
    {
        if ($this->customers->find($fields['email'], $store)) {
            throw new ModuleException('There is an account with this e-mail already');
        }
        // the same person again: one row, with the new answers
        $key = ['email' => mb_strtolower($fields['email']), 'store_id' => $store, 'state' => self::WAITING];
        $isNew = ! DB::table('laragento_account_request')->where($key)->exists();
        DB::table('laragento_account_request')->updateOrInsert($key, array_diff_key($fields, ['email' => 1]) + ['created_at' => gmdate('Y-m-d H:i:s')]);
        $isNew && $this->tellStore($fields, $store);
    }

    /** What the admin has corrected in the form is in $fields */
    public function approve(int $id, array $fields, string $author): CustomerEntity
    {
        return DB::transaction(function () use ($id, $fields, $author) {
            $request = $this->decide($id, self::APPROVED, $author);
            $customer = $this->create($fields, (int) $request->store_id);
            DB::table('laragento_account_request')->where('id', $id)->update(['customer_id' => $customer->entity_id]);

            return $customer;
        });
    }

    public function reject(int $id, ?string $answer, string $author): void
    {
        $request = $this->decide($id, self::REJECTED, $author, $answer);
        $this->letters->send(new SendLetter($request->email, __('Your request for an account'), __('We cannot open an account for you.').($answer ? "\n\n{$answer}" : '')));
    }

    /** @param array{email: string, firstname: string, lastname: string, group?: ?int, company?: ?string} $fields a company that is not there yet is made */
    public function create(array $fields, int $store): CustomerEntity
    {
        return DB::transaction(function () use ($fields, $store) {
            $this->isAdmin = true;
            try {
                // nobody knows this password, the customer sets another one
                $customer = $this->customers->register($fields['email'], Str::password(40), $fields['firstname'], $fields['lastname'], $store);
            } finally {
                $this->isAdmin = false;
            }
            // an admin has made or approved the account, and the letter with the link to set the password shows that the e-mail is right
            $customer->confirmation && $this->customers->confirm((int) $customer->entity_id, (string) $customer->confirmation);
            if (isset($fields['group'])) {
                DB::table('customer_entity')->where('entity_id', $customer->entity_id)->update(['group_id' => $fields['group']]);
            }
            if (trim($fields['company'] ?? '') !== '') {
                $this->companies->assign($customer->entity_id, $this->companies->idOf($fields['company']) ?? $this->companies->create($fields['company']));
            }
            $letter = new SendLetter($customer->email, __('Your account is ready'), __('To set your password, open this link: :link', ['link' => $this->links->of($customer, now()->addDays(7))])
                ."\n\n".__('It works for seven days and only once. Later use "Forgot Your Password?" on the login page.'));
            DB::afterCommit(fn () => $this->letters->send($letter));

            return $customer->refresh();
        });
    }

    /** Also in the API, and in any other code */
    public function registering(CustomerRegistering $registering): void
    {
        $this->isAdmin || throw new ModuleException(__('Accounts are opened by request: fill in the form, and we will write to you.'));
    }

    protected function decide(int $id, string $state, string $author, ?string $answer = null): object
    {
        // two admins at the same time: only one of them decides
        $isMine = DB::table('laragento_account_request')->where(['id' => $id, 'state' => self::WAITING])
            ->update(['state' => $state, 'author' => $author, 'answer' => $answer, 'decided_at' => gmdate('Y-m-d H:i:s')]);

        return $isMine ? $this->find($id) : throw new ModuleException('This request is decided already');
    }

    /** To the address in Stores > Configuration > General > Contacts. The request is saved also when the letter cannot be sent */
    protected function tellStore(array $fields, int $store): void
    {
        try {
            $text = __('A request for an account').(empty($fields['company']) ? '' : ", {$fields['company']}").(empty($fields['message']) ? '' : "\n\n{$fields['message']}");
            $this->emails->sendContact("{$fields['firstname']} {$fields['lastname']}", $fields['email'], $text, (string) ($fields['telephone'] ?? ''), $store, url('/'));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
