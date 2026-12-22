<?php

namespace Spawn\Laravel\Translation;

use Carbon\FactoryImmutable;
use Carbon\Translator;
use Spawn\Laravel\Foundation\RequestContext;

/**
 * Carbon's translator, with the locale of each request.
 *
 * Carbon keeps one translator for the process, and its service provider sets the locale on it
 * whenever `App::setLocale()` runs. Shared, `diffForHumans()` and `translatedFormat()` answer in
 * the language another request chose, and go on doing so after it has ended. The locale a request
 * sets is kept in its context here; the messages, which are the same for everyone, stay shared.
 *
 * What bootstrap left on Carbon's own translator is what a request that sets nothing gets.
 */
final class AsyncCarbonTranslator extends Translator
{
    public const CTX_KEY = 'carbon.locale';

    /** Off while a copy of this object works out what a locale stands for. */
    private bool $perRequest = false;

    /** @var array<string, string> the locale Carbon takes for each one asked for: `pt-br` is `pt_BR` */
    private array $resolved = [];

    /**
     * Put this translator in place of Carbon's, once per worker and after boot. A translator of
     * the application's own is left alone.
     */
    public static function install(): void
    {
        $factory = FactoryImmutable::getDefaultInstance();
        $current = $factory->getTranslator();

        if ($current::class !== Translator::class && ! $current instanceof self) {
            error_log('[async] Carbon translates with '.$current::class.', not '.Translator::class
                .': it is left as it is, and its locale is shared by every request of the worker');

            return;
        }

        $factory->setTranslator(self::from($current));

        // A process that starts one application after another has the last one's translator here,
        // and boot has written the locale of this one to the context it runs in.
        RequestContext::current()->unset(self::CTX_KEY);
    }

    private static function from(Translator $current): self
    {
        $translator = new self($current->getLocale());
        $translator->aliases = $current->aliases;
        $translator->setDirectories($current->getDirectories());

        foreach ($current->getMessages() as $locale => $messages) {
            $translator->setMessages($locale, $messages);
        }

        $translator->setFallbackLocales($current->getFallbackLocales());
        $translator->perRequest = true;

        return $translator;
    }

    public function getLocale(): string
    {
        if (! $this->perRequest) {
            return parent::getLocale();
        }

        return RequestContext::current()->find(self::CTX_KEY) ?? parent::getLocale();
    }

    public function setLocale($locale): void
    {
        if (! $this->perRequest) {
            parent::setLocale($locale);

            return;
        }

        RequestContext::current()->set(self::CTX_KEY, $this->resolved[$locale] ?? $this->resolve($locale), replace: true);
    }

    /**
     * What Carbon's own setLocale() makes of a locale, with its messages loaded here.
     *
     * Carbon works that out while it writes its one locale, and it reads message files on the
     * way, where another coroutine may run; so a copy does the work.
     */
    private function resolve(string $locale): string
    {
        $current = $this->getLocale();

        $copy = clone $this;
        $copy->perRequest = false;
        $copy->setLocale($current);
        $copy->setLocale($locale);

        foreach (array_keys($copy->messages) as $loaded) {
            $this->loadMessagesFromFile($loaded);
        }

        $resolved = $copy->getLocale();

        // A locale Carbon does not know leaves the one before it, which is this request's.
        if ($resolved !== $current) {
            $this->resolved[$locale] = $resolved;
        }

        return $resolved;
    }
}
