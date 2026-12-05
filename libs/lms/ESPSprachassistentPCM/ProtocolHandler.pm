package Plugins::ESPSprachassistentPCM::ProtocolHandler;

use strict;
use warnings;
use base qw(Slim::Player::Protocols::HTTP);

sub bufferThreshold { 4 }

1;
