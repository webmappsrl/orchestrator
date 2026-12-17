<?php

namespace App\Nova;

use Laravel\Nova\Panel;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Nova\Fields\Badge;
use Laravel\Nova\Fields\BelongsTo;
use Laravel\Nova\Fields\ID;
use Laravel\Nova\Fields\Date;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Fields\Number;
use Laravel\Nova\Fields\Select;
use Laravel\Nova\Fields\Boolean;
use Laravel\Nova\Fields\HasMany;
use Laravel\Nova\Fields\Currency;
use Datomatic\NovaMarkdownTui\MarkdownTui;
use Laravel\Nova\Http\Requests\NovaRequest;
use App\Enums\ContractStatus;
use App\Models\Customer as CustomerModel;
use App\Nova\Filters\ContractStatusFilter;
use App\Nova\Filters\CustomerOwnerFilter;
use App\Nova\Filters\CustomerStatusFilter;
use App\Nova\Actions\EditCustomerStatus;
use App\Enums\CustomerStatus;
use App\Enums\UserRole;
use App\Nova\Metrics\CustomersByStatus;
use Datomatic\NovaMarkdownTui\Enums\EditorType;
use Illuminate\Database\Eloquent\Model;
use Laravel\Nova\Fields\Textarea;
use App\Nova\QuoteNoFilter;
use Ebess\AdvancedNovaMediaLibrary\Fields\Files;
use Laravel\Nova\Tabs\Tab;

class Customer extends Resource
{
    /**
     * The model the resource corresponds to.
     *
     * @var class-string<\App\Models\Customer>
     */
    public static $model = \App\Models\Customer::class;

    /**
     * The single value that should be used to represent the resource when being displayed.
     *
     * @var string
     */
    public static $title = 'name';

    /**
     * The columns that should be searched.
     *
     * @var array
     */
    public static $search = [
        'name',
        'domain_name',
        'full_name',
        'acronym',
        'email',
        'owner.name',
        'associatedUser.name',
    ];

    public static function label()
    {
        return __('Customers');
    }

    /**
     * Get the plural label of the resource.
     *
     * @return string
     */
    public static function singularLabel()
    {
        return __('Customer');
    }
    /**
     * Get the fields displayed by the resource.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function fields(NovaRequest $request)
    {
        return [
            Tab::group(__('Customer Details'), [
                Tab::make(__('Main'), [
                    ID::make()->sortable(),
                    Text::make(__('Contacts'), function () {
                        $string = '';
                        $name = $this->name;
                        $fullName = $this->full_name;
                        $emails = $this->email;
                        $acronym = $this->acronym;
                        $phone = $this->phone;
                        $mobilePhone = $this->mobile_phone;

                        if (isset($name) && isset($acronym)) {
                            $string .= $name . ' (' . e($acronym) . ')';
                        } elseif (isset($name)) {
                            $string .= $name;
                        }
                        if (isset($fullName)) {
                            $fullName = wordwrap($fullName, 40, "\n", true);
                            $fullName = explode("\n", $fullName);
                            $fullName = implode("</br>", $fullName);
                            $string .= '</br>' . $fullName;
                        }
                        if (isset($emails)) {
                            $mails = preg_split("/[\s,]+/", $this->email);
                            foreach ($mails as $key => $mail) {
                                $mails[$key] = "<a style='color:blue;' href='mailto:$mail'>$mail</a>";
                            }
                            $mails = implode(", </br>", $mails);
                            $string .= '</br> ' . $mails;
                        }
                        if (isset($phone) && trim((string) $phone) !== '') {
                            $string .= '</br>' . e($phone);
                        }
                        if (isset($mobilePhone) && trim((string) $mobilePhone) !== '') {
                            $string .= '</br>' . e($mobilePhone);
                        }
                        return $string ?: '-';
                    })->asHtml()
                        ->hideWhenCreating()
                        ->hideWhenUpdating()
                        ->showOnPreview(function (NovaRequest $request, $resource) {
                            return $resource->exists;
                        }),
                    Text::make('Name')
                        ->sortable()
                        ->rules('required', 'max:255')
                        ->creationRules('unique:customers,name')
                        ->onlyOnForms(),
                    Text::make('Full Name', 'full_name')
                        ->sortable()
                        ->nullable()
                        ->onlyOnForms(),
                    Textarea::make('Heading', 'heading')
                        ->nullable()
                        ->hideFromIndex(),
                    Text::make(__('Domain Name'), 'domain_name')
                        ->sortable()
                        ->nullable()
                        ->hideFromIndex()
                        ->displayUsing(function ($value) {
                            if (empty(trim((string) $value))) {
                                return $value;
                            }
                            $url = $value;
                            if (!preg_match('#^https?://#i', $url)) {
                                $url = 'https://' . $url;
                            }
                            return '<a class="link-default" target="_blank" href="' . e($url) . '">' . e($value) . '</a>';
                        })
                        ->asHtml(),
                    Text::make('Acronym', 'acronym')
                        ->sortable()
                        ->nullable()
                        ->hideFromIndex(),
                    Text::make(__('VAT Number'), 'vat')
                        ->sortable()
                        ->nullable()
                        ->hideFromIndex(),
                    Textarea::make(__('Address'), 'address')
                        ->nullable()
                        ->hideFromIndex(),
                    Text::make('Contact emails', 'email')
                        ->onlyOnForms(),
                    Text::make(__('Phone'), 'phone')
                        ->nullable()
                        ->rules('nullable', 'max:255', function ($attribute, $value, $fail) {
                            if ($error = $this->phoneValidationError($value, $this->phone)) {
                                $fail($error);
                            }
                        })
                        ->help(__('One or more phone numbers, separated by comma. :example', [
                            'example' => __('Example: +39 328 5360803'),
                        ]))
                        ->onlyOnForms(),
                    Text::make(__('Mobile phone'), 'mobile_phone')
                        ->nullable()
                        ->rules('nullable', 'max:255', function ($attribute, $value, $fail) {
                            if ($error = $this->phoneValidationError($value, $this->mobile_phone)) {
                                $fail($error);
                            }
                        })
                        ->help(__('One or more phone numbers, separated by comma. :example', [
                            'example' => __('Example: +39 328 5360803'),
                        ]))
                        ->onlyOnForms(),
                    $this->statusField($request),
                    BelongsTo::make(__('Owner'), 'owner', User::class)
                        ->sortable()
                        ->searchable()
                        ->nullable()
                        ->relatableQueryUsing(function (NovaRequest $request, Builder $query) {
                            $query->where(function (Builder $q) {
                                $q->whereJsonContains('roles', UserRole::Admin->value)
                                    ->orWhereJsonContains('roles', UserRole::Manager->value);
                            });
                            if ($request->filled('search')) {
                                $search = '%' . trim($request->search) . '%';
                                $query->where(function (Builder $q) use ($search) {
                                    $q->where('name', 'like', $search)
                                        ->orWhere('email', 'like', $search);
                                });
                            }
                        })
                        ->help(__('User who manages this customer (Admin or Manager).')),
                    BelongsTo::make(__('Associated User'), 'associatedUser', User::class)
                        ->sortable()
                        ->searchable()
                        ->nullable()
                        ->relatableQueryUsing(function (NovaRequest $request, Builder $query) {
                            $query->whereJsonContains('roles', UserRole::Customer->value);
                            if ($request->filled('search')) {
                                $search = '%' . trim($request->search) . '%';
                                $query->where(function (Builder $q) use ($search) {
                                    $q->where('name', 'like', $search)
                                        ->orWhere('email', 'like', $search);
                                });
                            }
                        })
                        ->help(__('User with Customer role associated to this customer.')),

                    // Utenti che appartengono a questo cliente (oc:9187, R1): tutti vedono i
                    // ticket del cliente, non solo il referente principale qui sopra.
                    HasMany::make(__('Members'), 'members', User::class),
                    Date::make(__('Contract Expiration Date'), 'contract_expiration_date')
                        ->sortable()
                        ->nullable()
                        ->hideFromIndex(),
                    Currency::make(__('Contract Value'), 'contract_value')
                        ->sortable()
                        ->currency('EUR')
                        ->nullable()
                        ->hideFromIndex(),
                    Badge::make(__('Contract Status'), function () {
                        return ContractStatus::fromExpirationDate(
                            $this->contract_expiration_date,
                            CustomerModel::EXPIRING_SOON_DAYS
                        )->value;
                    })
                        ->map(collect(ContractStatus::cases())->mapWithKeys(fn(ContractStatus $s) => [$s->value => $s->badgeStyle()])->toArray())
                        ->labels(collect(ContractStatus::cases())->mapWithKeys(fn(ContractStatus $s) => [$s->value => $s->label()])->toArray())
                        ->sortable('contract_expiration_date'),
                ]),
                Tab::make(__('Renewals'), [
                    Files::make(__('Invoices'), 'documents')
                        ->singleMediaRules('mimetypes:application/pdf')
                        ->hideFromIndex(),
                    Date::make(__('Contract Expiration Date'), 'contract_expiration_date')
                        ->sortable()
                        ->nullable()
                        ->hideFromIndex()
                        ->onlyOnDetail(),
                    Currency::make(__('Contract Amount'), 'contract_value')
                        ->sortable()
                        ->currency('EUR')
                        ->nullable()
                        ->hideFromIndex()
                        ->onlyOnDetail(),
                ]),
                Tab::make(__('Quotes'), [
                    HasMany::make(__('Quotes'), 'quotes', QuoteNoFilter::class),
                ]),
                Tab::make(__('Tickets'), [
                    HasMany::make(__('Open Tickets'), 'openTickets', CustomerTickets::class),
                ]),
            ])->withToolbar(),
            new Panel(__('Notes'), [
                MarkdownTui::make(__('Notes'), 'notes')
                    ->initialEditType(EditorType::MARKDOWN)
                    ->hideFromIndex(),
                MarkdownTui::make('Migration Note', 'migration_note')
                    ->hideFromIndex()
                    ->initialEditType(EditorType::MARKDOWN),
            ]),
            Text::make('Scores', function () {
                $string = '';
                $scoreCash = $this->score_cash;
                $scorePain = $this->score_pain;
                $scoreBusiness = $this->score_business;
                if (isset($scoreCash)) {
                    $string .= 'Cash: ' . $scoreCash;
                }
                if (isset($scorePain)) {
                    $string .= '</br> Pain: ' . $scorePain;
                }
                if (isset($scoreBusiness)) {
                    $string .= '</br> Business: ' . $scoreBusiness;
                }
                return $string;
            })->asHtml()
                ->hideWhenCreating()
                ->hideWhenUpdating()
                ->hideFromIndex()
                ->hideFromDetail(),
            Number::make('Score Cash', 'score_cash')
                ->sortable()
                ->nullable()
                ->onlyOnForms()
                ->hideFromIndex()
                ->hideFromDetail()
                ->hideWhenCreating()
                ->hideWhenUpdating(),
            Number::make('Score Pain', 'score_pain')
                ->sortable()
                ->nullable()
                ->onlyOnForms()
                ->hideFromIndex()
                ->hideFromDetail()
                ->hideWhenCreating()
                ->hideWhenUpdating(),
            Number::make('Score Business', 'score_business')
                ->sortable()
                ->nullable()
                ->onlyOnForms()
                ->hideFromIndex()
                ->hideFromDetail()
                ->hideWhenCreating()
                ->hideWhenUpdating(),
        ];
    }

    /**
     * Reuses the model's own phone normalization (Unicode spaces incl. NBSP
     * to a plain space, zero-width/invisible chars stripped) so the "did
     * this value actually change" comparison below doesn't diverge from
     * what gets persisted by CustomerModel::setPhoneAttribute()/setMobilePhoneAttribute().
     */
    private function normalizePhoneFieldValue(?string $value): string
    {
        return CustomerModel::normalizePhoneString($value) ?? '';
    }

    /**
     * Structural sanity check for a single phone number, no external
     * dependency: an explicit "+" prefix is treated as an international
     * number (8-15 digits, per E.164 bounds); otherwise the number is
     * assumed Italian (6-11 digits, covering landlines and mobiles).
     * This intentionally isn't a per-country numbering-plan validation.
     */
    private function isValidPhoneFragment(string $fragment): bool
    {
        if (!preg_match('/^[\d+\s\-.()]+$/', $fragment)) {
            return false;
        }

        $digits = preg_replace('/[^\d+]/', '', $fragment) ?? '';
        if ($digits === '') {
            return false;
        }

        if ($digits[0] === '+') {
            return (bool) preg_match('/^\+\d{8,15}$/', $digits);
        }

        return (bool) preg_match('/^\d{6,11}$/', $digits);
    }

    /**
     * Validates one or more comma-separated phone numbers.
     *
     * Skips validation entirely when the (normalized) value matches what is
     * already persisted, so a pre-existing legacy number that no longer
     * passes this validation doesn't block saving unrelated field changes.
     */
    public function phoneValidationError(?string $value, ?string $existingValue): ?string
    {
        if (blank($value)) {
            return null;
        }

        $normalized = $this->normalizePhoneFieldValue($value);
        if ($normalized === $this->normalizePhoneFieldValue($existingValue)) {
            return null;
        }

        $fragments = collect(explode(',', $normalized))
            ->map(fn ($fragment) => trim($fragment))
            ->filter(fn ($fragment) => $fragment !== '');

        foreach ($fragments as $fragment) {
            if (!$this->isValidPhoneFragment($fragment)) {
                return __('One or more numbers are not in a valid phone format. :example', [
                    'example' => __('Example: +39 328 5360803'),
                ]);
            }
        }

        return null;
    }

    /**
     * Status field: Badge with colors on index/detail.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return \Laravel\Nova\Fields\Field
     */
    protected function statusField(NovaRequest $request)
    {
        $isEdit = $request->isCreateOrAttachRequest() || $request->isUpdateOrUpdateAttachedRequest();
        if ($isEdit) {
            return Select::make(__('Status'), 'status')
                ->options(
                    collect(CustomerStatus::cases())->mapWithKeys(function ($status) {
                        return [$status->value => __(ucfirst($status->value))];
                    })->toArray()
                )
                ->sortable()
                ->default(CustomerStatus::Unknown->value)
                ->displayUsing(function ($value) {
                    return __(ucfirst($value));
                });
        }
        return Badge::make(__('Status'), 'status')
            ->map(collect(CustomerStatus::cases())->mapWithKeys(fn(CustomerStatus $s) => [$s->value => $s->badgeStyle()])->toArray())
            ->labels(collect(CustomerStatus::cases())->mapWithKeys(fn(CustomerStatus $s) => [$s->value => __(ucfirst($s->value))])->toArray())
            ->sortable();
    }

    /**
     * Get the cards available for the request.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function cards(NovaRequest $request)
    {
        return [
            (new CustomersByStatus(CustomerStatus::Opportunity))->width('1/3'),
            (new CustomersByStatus(CustomerStatus::Active))->width('1/3'),
            (new CustomersByStatus(CustomerStatus::Unknown))->width('1/3'),
        ];
    }

    /**
     * Get the filters available for the resource.
     *
     * @return array
     */
    public function filters(NovaRequest $request)
    {
        return [
            new CustomerStatusFilter(),
            new CustomerOwnerFilter(),
            new ContractStatusFilter(),
        ];
    }

    /**
     * Get the lenses available for the resource.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function lenses(NovaRequest $request)
    {
        return [];
    }

    /**
     * Get the actions available for the resource.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function actions(NovaRequest $request)
    {
        return [
            new EditCustomerStatus(),
        ];
    }

    /**
     * Exclude customers marked as "Lost" from the index.
     *
     * This ensures they don't appear in the index view.
     */
    public static function indexQuery(NovaRequest $request, $query)
    {
        return $query->where('status', '!=', CustomerStatus::Lost->value);
    }
}
