package Plugins::ESPSprachassistentPCM::Plugin;

use strict;
use warnings;
use base qw(Slim::Plugin::Base);
use Slim::Control::Request;
use Slim::Networking::Slimproto;
use Slim::Player::ProtocolHandlers;
use Plugins::ESPSprachassistentPCM::ProtocolHandler ();

my $voice_url = qr{\Ahttp://(?:10\.\d{1,3}\.\d{1,3}|172\.(?:1[6-9]|2[0-9]|3[01])\.\d{1,3}|192\.168\.\d{1,3})\.\d{1,3}:8767/voice/[a-f0-9]{32}\.wav\z};
my $handler_class = 'Plugins::ESPSprachassistentPCM::ProtocolHandler';
my $clock_limit_ms = 620000; # ESP conversation limit plus playback cleanup

sub initPlugin {
    my $class = shift;
    $class->SUPER::initPlugin(@_);
    Slim::Player::ProtocolHandlers->registerURLHandler($voice_url, $handler_class);
    Slim::Control::Request::addDispatch(['esppcm', 'info'], [1, 1, 0, \&info]);
    Slim::Control::Request::addDispatch(['esppcm', 'clock'], [1, 1, 0, \&clock]);
}

sub player {
    my ($request) = @_;
    my $client = $request->client;
    return $client if $client && $client->isa('Slim::Player::SoftSqueeze')
        && $client->connected && !$client->isSynced(1);
    return;
}

sub info {
    my ($request) = @_;
    if (my $client = player($request)) {
        $request->addResult('version', 1);
        $request->addResult('peer', $client->ip);
        my $probe = 'http://192.168.0.1:8767/voice/' . ('0' x 32) . '.wav';
        my $handler = Slim::Player::ProtocolHandlers->handlerForURL($probe);
        if (defined $handler && $handler eq $handler_class) {
            $request->addResult('buffer_kib', $handler->bufferThreshold());
        }
    }
    $request->setStatusDone();
}

sub clock {
    my ($request) = @_;
    if (my $client = player($request)) {
        my $song = $client->controller->playingSong;
        my $track = $song && $song->currentTrack;
        if ($track && $track->url =~ $voice_url) {
            my ($ticks, $elapsed) = Slim::Networking::Slimproto::getPlayPointData($client);
            my $started = $client->streamStartTimestamp;
            $request->addResult('url', $track->url);
            if (defined $started && defined $ticks && (($ticks - $started) & 0xffffffff) < 0x80000000
                && defined $elapsed && $elapsed <= $clock_limit_ms) {
                $request->addResult('played_ms', $elapsed);
            }
            $client->stream('t');
        }
    }
    $request->setStatusDone();
}

1;
