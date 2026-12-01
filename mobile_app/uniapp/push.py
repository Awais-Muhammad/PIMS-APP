"""Optional FCM registration. Works only if the APK was built with Firebase resources (see build/make_firebase_resources.py).
Silently does nothing otherwise - in-app notifications keep working through polling."""
import threading


def fetch_token(callback):
    def work():
        try:
            from jnius import autoclass, PythonJavaClass, java_method  # type: ignore
            FirebaseMessaging = autoclass("com.google.firebase.messaging.FirebaseMessaging")
            task = FirebaseMessaging.getInstance().getToken()

            class Listener(PythonJavaClass):
                __javainterfaces__ = ["com/google/android/gms/tasks/OnCompleteListener"]
                __javacontext__ = "app"

                @java_method("(Lcom/google/android/gms/tasks/Task;)V")
                def onComplete(self, t):
                    try:
                        if t.isSuccessful():
                            callback(str(t.getResult()))
                    except Exception:
                        pass

            task.addOnCompleteListener(Listener())
        except Exception:
            pass
    threading.Thread(target=work, daemon=True).start()
