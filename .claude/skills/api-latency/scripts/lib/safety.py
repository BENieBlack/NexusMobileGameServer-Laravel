"""計測先の制限。localhost / 127.0.0.1 / ::1 以外は拒否する（解除の手段は作らない）。"""
from urllib.parse import urlparse

ALLOWED_HOSTS = ("localhost", "127.0.0.1", "::1")


class UnsafeTarget(Exception):
    pass


def check_base_url(base_url):
    """許可されたホストなら (scheme, host, port) を返す。それ以外は UnsafeTarget。"""
    try:
        u = urlparse(base_url)
        host = u.hostname
        port = u.port
    except ValueError as e:
        raise UnsafeTarget("URL を解釈できません: %s" % e)
    if u.scheme not in ("http", "https"):
        raise UnsafeTarget("http:// か https:// で始まる URL にしてください")
    if host is None or host.lower() not in ALLOWED_HOSTS:
        raise UnsafeTarget("計測できるのは localhost / 127.0.0.1 / ::1 だけです（QA・本番には向けません）")
    if u.username or u.password:
        raise UnsafeTarget("URL に認証情報は含められません")
    if port is None:
        port = 443 if u.scheme == "https" else 80
    return u.scheme, host.lower(), port
