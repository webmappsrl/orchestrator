<?php

namespace App\Nova;

use App\Enums\UserRole;
use App\Models\Project;
use Laravel\Nova\Fields\ID;
use Illuminate\Http\Request;
use Laravel\Nova\Fields\Text;
use Laravel\Nova\Fields\Select;
use Illuminate\Validation\Rules;
use Laravel\Nova\Fields\Boolean;
use Laravel\Nova\Fields\HasMany;
use Laravel\Nova\Fields\HasOne;
use Laravel\Nova\Fields\Gravatar;
use Laravel\Nova\Fields\Password;
use App\Nova\Project as NovaProject;
use Laravel\Nova\Fields\MultiSelect;
use Laravel\Nova\Fields\BelongsToMany;
use Overtrue\LaravelFavorite\Favorite;
use Laravel\Nova\Http\Requests\NovaRequest;
use App\Nova\Actions\AdminRemoveFavoriteProjects;
use App\Nova\Actions\AdminAddFavoriteProjectsAction;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Nova\Actions\AdminRemoveFavoriteProjectsAction;
use Laravel\Nova\Fields\FormData;

class User extends Resource
{
    /**
     * The model the resource corresponds to.
     *
     * @var string
     */
    public static $model = \App\Models\User::class;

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
        'id',
        'name',
        'email',
    ];

    /**
     * Get the fields displayed by the resource.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function fields(NovaRequest $request)
    {
        return [
            ID::make()->sortable(),

            Gravatar::make()->maxWidth(50),

            Text::make('Name')
                ->sortable()
                ->rules('required', 'max:255'),

            Text::make('Email')
                ->sortable()
                ->rules('required', 'email', 'max:254')
                ->creationRules('unique:users,email')
                ->updateRules('unique:users,email,{{resourceId}}'),

            MultiSelect::make('Roles')->options(collect(UserRole::cases())->pluck('name', 'value')),

            Password::make('Password')
                ->onlyOnForms()
                ->creationRules('required', Rules\Password::defaults())
                ->updateRules('nullable', Rules\Password::defaults()),

            Text::make('Slack User ID', 'slack_user_id')
                ->nullable()
                ->hideFromIndex()
                ->help('ID utente Slack (es. U0123456789). Usato per verificare la presenza online.'),

            Text::make(__('Associated Customer'), function () {
                $customer = $this->associatedCustomer;
                if (! $customer) {
                    return '—';
                }
                $url = url("/resources/customers/{$customer->id}");
                return "<a href='{$url}' class='no-underline dim text-primary font-bold'>{$customer->name}</a>";
            })->asHtml(),
            // Cliente di appartenenza (oc:9187, R1): diverso da «Associated Customer»,
            // che mostra il cliente di cui questa persona è il referente principale.
            \Laravel\Nova\Fields\BelongsTo::make(__('Customer'), 'customer', Customer::class)
                ->nullable()
                ->searchable()
                ->canSee(function ($request) {
                    return $request->user()->hasRole(UserRole::Admin)
                        || $request->user()->hasRole(UserRole::Manager);
                }),

            BelongsToMany::make('Apps', 'authorizedApps', \App\Nova\App::class),
            HasMany::make('Epics'),
            HasMany::make('Stories'),
            HasMany::make('Quotes', 'quotes', Quote::class),
            Text::make(__('Favorite Projects'), function () {
                $projects = [];
                $userFavorites = $this->getFavoriteItems(Project::class)->get();
                foreach ($userFavorites as $project) {
                    $projects[] = '<a href="/resources/projects/' . $project->id . '" style="color:green; font-weight:bold; margin: 0 5px">' . $project->name . '</a>';
                }
                return implode('|', $projects);
            })->asHtml()->onlyOnDetail(),
            Boolean::make('Help Desk Chat', 'help_desk_chat')
                ->onlyOnForms()
                ->canSee(function ($request) {
                    return $request->user()->hasRole(UserRole::Admin);
                }),
            Boolean::make('Help Desk Chat', 'help_desk_chat')
                ->onlyOnDetail(),
            Text::make('Help Desk Chat URL')
                ->onlyOnForms()
                ->dependsOn(['help_desk_chat'], function (Text $field, NovaRequest $request, FormData $formData) {
                    if ($formData->boolean('help_desk_chat') === true) {
                        $field->show()->rules('required', 'url');
                    } else {
                        $field->hide();
                    }
                }),

            Text::make('Help Desk Chat URL')
                ->onlyOnDetail()
                ->canSee(function ($request) {
                    return $this->help_desk_chat;
                })
                ->asHtml()
                ->resolveUsing(function () {
                    $url = $this->help_desk_chat_url;
                    return '<a style="color: darkblue;" href="' . $url . '" target="_blank">' . $url . '</a>';
                }),

        ];
    }

    /**
     * Get the cards available for the request.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function cards(NovaRequest $request)
    {
        return [];
    }

    /**
     * Get the filters available for the resource.
     *
     * @param  \Laravel\Nova\Http\Requests\NovaRequest  $request
     * @return array
     */
    public function filters(NovaRequest $request)
    {
        return [];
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
            (new \App\Nova\Actions\GeneratePerformanceReportAction())
                ->showInline()
                ->canSee(fn($request) => $request->user()?->hasRole(\App\Enums\UserRole::Admin)
                    || $request->user()?->hasRole(\App\Enums\UserRole::Manager)),

            (new AdminAddFavoriteProjectsAction($request->resourceId))->canSee(
                function ($request) {
                    return $request->user()->hasRole(UserRole::Admin);
                }
            )
                ->showInline()
                ->confirmText('Are you sure you want to add this project to the user\'s favorites?')
                ->confirmButtonText('Add')
                ->cancelButtonText("Don't add"),

            (new AdminRemoveFavoriteProjectsAction($request->resourceId))->canSee(
                function ($request) {
                    return $request->user()->hasRole(UserRole::Admin);
                }
            )
                ->showInline()
                ->confirmText('Are you sure you want to remove this project from the user\'s favorites?')
                ->confirmButtonText('Remove')
                ->cancelButtonText("Don't remove"),
        ];
    }
}
