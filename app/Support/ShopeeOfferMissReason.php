<?php

namespace App\Support;

enum ShopeeOfferMissReason: string
{
    case AccountUnconfigured = 'account_unconfigured';
    case InvalidInput = 'invalid_input';
    case NegativeCache = 'negative_cache';
    case CacheOnlyMiss = 'cache_only_miss';
    case DeadlineExhausted = 'deadline_exhausted';
    case LockBusy = 'lock_busy';
    case LookupException = 'lookup_exception';
    case AccountMismatch = 'account_mismatch';
    case SessionUnverified = 'session_unverified';
    case CookieUnavailable = 'cookie_unavailable';
    case BridgeUnconfigured = 'bridge_unconfigured';
    case Cooldown = 'cooldown';
    case RateLimited = 'rate_limited';
    case AccessRefused = 'access_refused';
    case VerificationRequired = 'verification_required';
    case VerificationOrAccessRefused = 'verification_or_access_refused';
    case AuthenticationRequired = 'authentication_required';
    case CsrfRejected = 'csrf_rejected';
    case OperatorRequired = 'operator_required';
    case WorkerBusy = 'worker_busy';
    case WorkerConnecting = 'worker_connecting';
    case SessionChanged = 'session_changed';
    case NoOffer = 'no_offer';
    case InvalidJob = 'invalid_job';
    case HttpRedirect = 'http_redirect';
    case HttpClientError = 'http_client_error';
    case HttpServerError = 'http_server_error';
    case ProviderRejected = 'provider_rejected';
    case MalformedEnvelope = 'malformed_envelope';
    case MalformedOffer = 'malformed_offer';
    case ItemMismatch = 'item_mismatch';
    case ShopMismatch = 'shop_mismatch';
    case CommissionDetailMissing = 'commission_detail_missing';
    case CapMalformed = 'cap_malformed';
    case CapUnverified = 'cap_unverified';
    case MalformedProduct = 'malformed_product';
    case InvalidRates = 'invalid_rates';
    case ConnectionFailure = 'connection_failure';
    case TransportException = 'transport_exception';
    case ReferenceOpenApi = 'reference_open_api';
    case ReferenceDataApi = 'reference_data_api';
    case ReferenceUnavailable = 'reference_unavailable';
}
