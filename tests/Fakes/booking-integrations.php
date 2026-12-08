<?php

namespace Goldnead\StatamicBooking\Tests\Fakes;

use Illuminate\Support\Facades\Facade;

class LeadHubFacade extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'leadhub';
    }
}

class WebhookManagerFacade extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'webhook-manager';
    }
}

class EmailTemplatesFacade extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'email-templates';
    }
}

class_alias(LeadHubFacade::class, 'Goldnead\Leadhub\Facades\LeadHub');
class_alias(WebhookManagerFacade::class, 'Goldnead\WebhookManager\Facades\WebhookManager');
class_alias(EmailTemplatesFacade::class, 'Goldnead\EmailTemplates\Facades\EmailTemplates');
