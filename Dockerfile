FROM python:3.11-slim

WORKDIR /app

# Copy the application
COPY . /app

# Install dependencies
RUN pip install --no-cache-dir -r requirements.txt

# Expose the port (matches PORT env var default in server.py)
EXPOSE 8082

# Run the server
CMD ["python", "server.py"]

