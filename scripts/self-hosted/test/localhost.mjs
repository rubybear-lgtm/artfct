// Browsers send every *.localhost name to this machine; Node asks DNS. Loaded
// with --import, this makes Node do what a browser does.
import dns from 'node:dns';

const lookup = dns.lookup;

dns.lookup = (hostname, options, callback) =>
    lookup(
        hostname.endsWith('.localhost') ? '127.0.0.1' : hostname,
        options,
        callback,
    );
