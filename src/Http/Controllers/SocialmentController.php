<?php

namespace ChrisReedIO\Socialment\Http\Controllers;

use ChrisReedIO\Socialment\Exceptions\AbortedLoginException;
use ChrisReedIO\Socialment\Facades\Socialment;
use ChrisReedIO\Socialment\Models\ConnectedAccount;
use ChrisReedIO\Socialment\SocialmentPlugin;
use Exception;
use Filament\Facades\Filament;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use JetBrains\PhpStorm\Deprecated;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use SocialiteProviders\Manager\OAuth2\User;
use Symfony\Component\HttpFoundation\RedirectResponse;

use function redirect;
use function request;

class SocialmentController extends BaseController
{
    /**
     * @deprecated All panel redirects go through the redirectPanel method now
     */
    public function redirect(string $provider): RedirectResponse
    {
        return $this->getProviderRedirect($provider);
    }

    public function redirectSpa(string $provider): RedirectResponse
    {
        // Store the referring url in the session
        request()->session()->put('socialment.intended.url', request()->headers->get('referer'));

        return $this->getProviderRedirect($provider);
    }

    public function redirectPanel(string $provider, string $panelId): RedirectResponse
    {
        $referer = request()->headers->get('referer');
        if (! request()->session()->exists('socialment.intended.url')) {
            request()->session()->put('socialment.intended.url', $referer);
        }

        return $this->getProviderRedirect($provider);
    }

    private function getProviderRedirect(string $providerName): \Illuminate\Http\RedirectResponse
    {
        $providerConfig = $this->getProviderConfig($providerName);

        /** @var AbstractProvider $provider */
        $provider = Socialite::driver($providerName);
        if (! empty($providerConfig['scopes'])) {
            $provider->scopes($providerConfig['scopes']);
        }

        return $provider->redirect();
    }

    /**
     * Resolve the configuration for a registered provider.
     *
     * Unknown providers (e.g. someone hitting /login/foo) are a missing
     * resource, not a server error, so abort with a 404 instead of letting
     * Socialite throw and surface as a 500.
     *
     * @return array<string, mixed>
     */
    private function getProviderConfig(string $providerName): array
    {
        $providers = App::make(SocialmentPlugin::class)->getProviders();

        abort_unless(array_key_exists($providerName, $providers), 404);

        return $providers[$providerName];
    }

    public function callback(string $provider): RedirectResponse
    {
        try {
            /** @var User $socialUser */
            $socialUser = Socialite::driver($provider)->user();

            $tokenExpiration = match ($provider) {
                'azure' => now()->addSeconds($socialUser->expiresIn),
                default => null,
            };

            // Create a user or log them in...
            $connectedAccount = ConnectedAccount::firstOrNew([
                'provider' => $provider,
                'provider_user_id' => $socialUser->getId(),
            ], [
                'name' => $socialUser->getName(),
                'nickname' => $socialUser->getNickname(),
                'email' => $socialUser->getEmail(),
                'avatar' => $socialUser->getAvatar(),
                'token' => $socialUser->token,
                'refresh_token' => $socialUser->refreshToken,
                'expires_at' => $tokenExpiration,
            ]);

            if (! $connectedAccount->exists) {
                // Check for an existing user with this email
                // Create a new user if one doesn't exist
                $user = Socialment::createUser($connectedAccount);

                if ($user === null) {
                    throw new AbortedLoginException('This account is not authorized to log in.');
                }

                // Associate the user and save this connected account
                $connectedAccount->user()->associate($user)->save();
            } else {
                // Update the connected account with the latest data
                $connectedAccount->update([
                    'name' => $socialUser->getName(),
                    'nickname' => $socialUser->getNickname(),
                    'email' => $socialUser->getEmail(),
                    'avatar' => $socialUser->getAvatar(),
                    'token' => $socialUser->token,
                    'refresh_token' => $socialUser->refreshToken,
                    'expires_at' => $tokenExpiration,
                ]);
            }

            Socialment::executePreLogin($connectedAccount);

            Auth::login($connectedAccount->user);

            Socialment::executePostLogin($connectedAccount);
        } catch (InvalidStateException $e) {
            Session::flash('socialment.error', 'Something went wrong. Please try again.');
        } catch (ClientException $e) {
            Session::flash('socialment.error', 'We had a problem contacting the authentication server. Please try again.');
        } catch (AbortedLoginException $e) {
            Session::flash('socialment.error', $e->getMessage());
        } catch (Exception $e) {
            Log::error('Socialment callback error', ['exception' => $e]);
            Session::flash('socialment.error', 'An error occurred during sign-in. Please try again.');
        }

        return redirect()->to($this->getRedirectUrl());
    }

    /**
     * The intended url comes from the Referer header, so only follow it back to
     * this app or the configured SPA; anything else falls back to the login page.
     */
    private function getRedirectUrl(): string
    {
        $intended = request()->session()->pull('socialment.intended.url');
        if (is_string($intended) && $intended !== '') {
            $url = url($intended);
            $allowedOrigins = [request()->getSchemeAndHttpHost(), $this->origin(config('socialment.spa.home'))];
            if (in_array($this->origin($url), $allowedOrigins, true)) {
                return $url;
            }
        }

        return Filament::getLoginUrl();
    }

    private function origin(mixed $url): ?string
    {
        $parts = is_string($url) ? parse_url($url) : false;
        if (! $parts || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }

        return strtolower($parts['scheme'] . '://' . $parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
