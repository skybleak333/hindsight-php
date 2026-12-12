<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Symfony\Webhook;

use Fedoseev\Hindsight\Exceptions\InvalidWebhookException;
use Fedoseev\Hindsight\WebhookEvent;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Receives Hindsight webhooks with symfony/webhook. HindsightBundle registers it:
 *
 *     framework:
 *         webhook:
 *             routing:
 *                 hindsight:
 *                     service: Fedoseev\Hindsight\Symfony\Webhook\HindsightRequestParser
 *                     secret: '%env(HINDSIGHT_WEBHOOK_SECRET)%'
 */
final class HindsightRequestParser extends AbstractRequestParser
{
    protected function getRequestMatcher(): RequestMatcherInterface
    {
        return new MethodRequestMatcher('POST');
    }

    protected function doParse(Request $request, #[SensitiveParameter] string $secret): HindsightEvent
    {
        try {
            return new HindsightEvent(WebhookEvent::verify(
                $request->getContent(),
                $request->headers->get('X-Hindsight-Signature-V2') ?? '',
                $secret,
            ));
        } catch (InvalidWebhookException $exception) {
            throw new RejectWebhookException(406, $exception->getMessage(), $exception);
        }
    }
}
