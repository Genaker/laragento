vcl 4.1;
# Varnish 7 and newer in front of the store, see "Varnish" in README.md. Change the two addresses below.
#
# The store itself says what can be kept: only an answer with "s-maxage" and "Cache-Tag" is, everything else goes through.

import std;

backend default {
    .host = "127.0.0.1";
    .port = "8080";
    .first_byte_timeout = 60s;
}

# the servers of Magento, which clear pages
acl purge {
    "localhost";
    "127.0.0.1";
    "::1";
}

sub vcl_recv {
    if (req.method == "PURGE") {
        if (client.ip !~ purge) {
            return (synth(405, "Not allowed"));
        }
        if (!req.http.X-Magento-Tags-Pattern) {
            return (synth(400, "X-Magento-Tags-Pattern is needed"));
        }
        ban("obj.http.Cache-Tag ~ " + req.http.X-Magento-Tags-Pattern);
        return (synth(200, "Purged"));
    }
    if (req.method != "GET" && req.method != "HEAD") {
        return (pass);
    }

    # "own" has pages of his own; with the signed cookie they are the ones of his customer group, store view and currency
    unset req.http.X-Group;
    if (req.http.Cookie ~ "(^|;\s*)X-Magento-Vary=") {
        set req.http.X-Group = regsub(req.http.Cookie, "^(.*;\s*)?X-Magento-Vary=([^;]*).*$", "\2");
    } elsif (req.http.Cookie ~ "(^|;\s*)store_visitor=own") {
        return (pass);
    }

    # an advertisement gets the same page
    if (req.url ~ "[?&](utm_\w+|gclid|gbraid|wbraid|fbclid|msclkid|mc_cid|mc_eid|_ga|srsltid)=") {
        set req.url = regsuball(req.url, "(utm_\w+|gclid|gbraid|wbraid|fbclid|msclkid|mc_cid|mc_eid|_ga|srsltid)=[^&]*&?", "");
        set req.url = regsub(req.url, "[?&]+$", "");
    }
    set req.url = std.querysort(req.url);

    # not the built-in rule, which keeps nothing for a visitor with any cookie
    return (hash);
}

sub vcl_hash {
    hash_data(req.http.X-Forwarded-Proto);
    hash_data(req.http.X-Group);
    # the address and the host are added by the built-in rule
}

sub vcl_backend_response {
    # how long, and how long an old page may be shown while a new one is made, is in Cache-Control
    if (beresp.status != 200 || beresp.http.Set-Cookie || !beresp.http.Cache-Tag || beresp.http.Cache-Control !~ "s-maxage") {
        set beresp.uncacheable = true;
        set beresp.ttl = 2m;
        return (deliver);
    }
    return (deliver);
}

sub vcl_deliver {
    if (resp.http.Cache-Tag) {
        # the browser asks each time, because only Varnish hears what was cleared
        set resp.http.Cache-Control = "private, no-cache";
        unset resp.http.Cache-Tag;
        unset resp.http.Age;
    }
    unset resp.http.Via;
    unset resp.http.X-Varnish;
    set resp.http.X-Varnish-Cache = "MISS";
    if (obj.hits > 0) {
        set resp.http.X-Varnish-Cache = "HIT";
    }
}
