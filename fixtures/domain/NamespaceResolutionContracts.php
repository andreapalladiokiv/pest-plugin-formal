<?php

declare(strict_types=1);

namespace {
    enum SharedCurrency: string
    {
        case USD = 'USD';
        case EUR = 'EUR';
    }
}

namespace PestFormalFixture\Domain\NamespaceResolution {
    use Pest\Formal\Contract\Requires;
    use SharedCurrency as ImportedGlobalCurrency;

    enum SharedCurrency: string
    {
        case USD = 'USD';
        case EUR = 'EUR';
    }

    final readonly class LocalWallet
    {
        public function __construct(
            public int $units,
            public SharedCurrency $currency,
        ) {}
    }

    final readonly class GlobalWallet
    {
        public function __construct(
            public int $units,
            public ImportedGlobalCurrency $currency,
        ) {}
    }

    final class LocalNamespaceContract
    {
        #[Requires('$w->currency === SharedCurrency::USD')]
        public function isUsd(LocalWallet $w): bool
        {
            return $w->currency === SharedCurrency::USD;
        }

        #[Requires('SharedCurrency::USD === SharedCurrency::USD')]
        public function localTautology(): bool
        {
            return true;
        }
    }

    final class ImportedNamespaceContract
    {
        #[Requires('$w->currency === ImportedGlobalCurrency::USD')]
        public function isUsd(GlobalWallet $w): bool
        {
            return $w->currency === ImportedGlobalCurrency::USD;
        }
    }

    final class FullyQualifiedNamespaceContract
    {
        #[Requires('\SharedCurrency::USD === \SharedCurrency::USD')]
        public function globalTautology(): bool
        {
            return true;
        }
    }
}

namespace {
    enum GlobalMode: string
    {
        case On = 'on';
        case Off = 'off';
    }
}

namespace PestFormalFixture\Domain\NamespaceFallback {
    use Pest\Formal\Contract\Requires;
    use GlobalMode as ImportedGlobalMode;

    final class GlobalOnlyContract
    {
        #[Requires('true')]
        public function unqualified(GlobalMode $mode): bool
        {
            return true;
        }
    }

    final class ExplicitGlobalContract
    {
        #[Requires('true')]
        public function explicit(\GlobalMode $mode): bool
        {
            return true;
        }
    }

    final class ImportedGlobalContract
    {
        #[Requires('true')]
        public function imported(ImportedGlobalMode $mode): bool
        {
            return true;
        }
    }
}
