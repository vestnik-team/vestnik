from app.services.conversion import convert_document


def process_conversion(job_id: str, file_path: str):
    return convert_document(job_id, file_path)