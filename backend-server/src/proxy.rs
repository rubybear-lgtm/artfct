//! The client address behind a reverse proxy, for the audit trail.
//!
//! `X-Forwarded-For` is written by whoever sends the request, so it is read only
//! when the connection comes from a network the operator listed, and only back
//! to the first address outside those networks. Everything left of that address
//! was supplied by the client.

use std::net::{IpAddr, SocketAddr};
use std::str::FromStr;

/// Comma-separated addresses or CIDR ranges. Empty means no proxy is trusted.
pub const TRUSTED_PROXIES_ENV: &str = "ARTFCT_TRUSTED_PROXIES";

#[derive(Debug, Default, PartialEq, Eq)]
pub struct TrustedProxies(Vec<Network>);

#[derive(Debug, PartialEq, Eq)]
struct Network {
    address: IpAddr,
    prefix: u32,
}

impl Network {
    fn contains(&self, candidate: IpAddr) -> bool {
        match (self.address, candidate) {
            (IpAddr::V4(network), IpAddr::V4(candidate)) => {
                let shift = 32 - self.prefix;
                u32::from(network).checked_shr(shift) == u32::from(candidate).checked_shr(shift)
            }
            (IpAddr::V6(network), IpAddr::V6(candidate)) => {
                let shift = 128 - self.prefix;
                u128::from(network).checked_shr(shift) == u128::from(candidate).checked_shr(shift)
            }
            _ => false,
        }
    }
}

impl FromStr for Network {
    type Err = String;

    fn from_str(raw: &str) -> Result<Self, String> {
        let invalid = || format!("'{raw}' is not an IP address or CIDR range");
        let (address, prefix) = match raw.split_once('/') {
            Some((address, prefix)) => (address, Some(prefix)),
            None => (raw, None),
        };
        let address: IpAddr = address.parse().map_err(|_| invalid())?;
        let widest = if address.is_ipv4() { 32 } else { 128 };
        let prefix = match prefix {
            Some(prefix) => prefix.parse().map_err(|_| invalid())?,
            None => widest,
        };
        if prefix > widest {
            return Err(invalid());
        }
        Ok(Self { address, prefix })
    }
}

impl FromStr for TrustedProxies {
    type Err = String;

    fn from_str(raw: &str) -> Result<Self, String> {
        raw.split(',')
            .map(str::trim)
            .filter(|entry| !entry.is_empty())
            .map(str::parse)
            .collect::<Result<_, _>>()
            .map(Self)
    }
}

impl TrustedProxies {
    fn trusts(&self, address: IpAddr) -> bool {
        self.0.iter().any(|network| network.contains(address))
    }

    /// `forwarded_for` is every `X-Forwarded-For` header in the order received.
    /// An entry that is not an address ends the walk at the last hop known.
    pub fn client_ip<'a>(
        &self,
        peer: IpAddr,
        forwarded_for: impl DoubleEndedIterator<Item = &'a str>,
    ) -> IpAddr {
        let mut client = peer.to_canonical();
        for entry in forwarded_for.rev().flat_map(|header| header.rsplit(',')) {
            if !self.trusts(client) {
                break;
            }
            let Some(hop) = parse_hop(entry.trim()) else {
                break;
            };
            client = hop;
        }
        client
    }
}

fn parse_hop(entry: &str) -> Option<IpAddr> {
    entry
        .parse::<IpAddr>()
        .or_else(|_| entry.parse::<SocketAddr>().map(|address| address.ip()))
        .ok()
        .map(|address| address.to_canonical())
}

#[cfg(test)]
mod tests {
    use super::*;

    fn client(trusted: &str, peer: &str, forwarded_for: &[&str]) -> String {
        trusted
            .parse::<TrustedProxies>()
            .unwrap()
            .client_ip(peer.parse().unwrap(), forwarded_for.iter().copied())
            .to_string()
    }

    #[test]
    fn the_header_is_ignored_unless_the_peer_is_a_listed_proxy() {
        assert_eq!(client("", "10.0.0.2", &["203.0.113.9"]), "10.0.0.2");
        assert_eq!(
            client("10.0.0.0/8", "198.51.100.4", &["203.0.113.9"]),
            "198.51.100.4"
        );
    }

    #[test]
    fn a_listed_proxy_reports_its_client() {
        assert_eq!(
            client("10.0.0.0/8", "10.0.0.2", &["203.0.113.9"]),
            "203.0.113.9"
        );
        assert_eq!(client("10.0.0.0/8", "10.0.0.2", &[]), "10.0.0.2");
    }

    #[test]
    fn addresses_the_client_wrote_itself_are_not_believed() {
        assert_eq!(
            client(
                "10.0.0.0/8",
                "10.0.0.2",
                &["1.1.1.1, 203.0.113.9, 10.0.0.7"]
            ),
            "203.0.113.9"
        );
        assert_eq!(
            client("10.0.0.0/8", "10.0.0.2", &["1.1.1.1", "203.0.113.9"]),
            "203.0.113.9"
        );
        assert_eq!(
            client("10.0.0.0/8", "10.0.0.2", &["1.1.1.1, not-an-address"]),
            "10.0.0.2"
        );
    }

    #[test]
    fn ports_ipv6_and_mapped_addresses_are_understood() {
        assert_eq!(
            client("10.0.0.2", "::ffff:10.0.0.2", &["203.0.113.9:4711"]),
            "203.0.113.9"
        );
        assert_eq!(
            client("fd00::/8", "fd12::1", &["2001:db8::7"]),
            "2001:db8::7"
        );
        assert_eq!(
            client("0.0.0.0/0", "10.0.0.2", &["203.0.113.9"]),
            "203.0.113.9"
        );
    }

    #[test]
    fn a_malformed_list_is_refused() {
        for raw in [
            "proxy.internal",
            "10.0.0.0/33",
            "10.0.0.0/x",
            "10.0.0.0/8 10.1.0.0/16",
        ] {
            assert!(raw.parse::<TrustedProxies>().is_err(), "{raw}");
        }
    }
}
