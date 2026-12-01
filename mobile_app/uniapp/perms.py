class Perms:
    """Mirror of the server's effective permissions. The server enforces everything; this only hides UI."""

    def __init__(self, data=None, is_super=False):
        self.data = data or {"modules": {}, "permissions": {}}
        self.is_super = is_super

    def module_on(self, code):
        return self.is_super or bool(self.data.get("modules", {}).get(code))

    def can(self, perm):
        return self.is_super or bool(self.data.get("permissions", {}).get(perm))
