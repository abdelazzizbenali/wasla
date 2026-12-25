from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
import os
os.chdir('public')
class Preview(SimpleHTTPRequestHandler):
    def do_POST(self):
        self.send_response(204)
        self.send_header("X-Demo","1")
        self.end_headers()
    def send_head(self):
        if self.translate_path(self.path).endswith('.php'):
            self.send_response(204)
            self.send_header('X-Demo','1')
            self.end_headers()
            return None
        return super().send_head()
ThreadingHTTPServer(('0.0.0.0',8080),Preview).serve_forever()
